<?php
/**
 * lib/Reconcile.php — money that arrived and was not applied, as a queue.
 *
 * Audit 2026-12-05, finding 10: a Paystack charge this site could not post
 * (no such participant, a non-naira charge, a renewal for an email with no
 * account, a donation that failed to record) went to error_log and nowhere
 * else. Nobody reads error_log on a schedule, so the money was real, the
 * payer was told "paid", and the books never heard of it.
 *
 *   · record(): every charge the webhook could not apply becomes an open item
 *     with its reason (PaymentWebhook::handle calls it). A redelivery of the
 *     same reference bumps the item, it does not add another.
 *   · settle(): when a redelivery or a person posts it after all, the item
 *     closes itself as "applied".
 *   · resolve(): a person closes an item with one of the outcomes and a
 *     reason of at least ten characters. Nothing leaves the queue unexplained.
 *   · sweep(): once a day, Paystack's own list of successful charges for the
 *     last two days is compared with what this site knows (dues and courses,
 *     donations, NGV fees). Anything Paystack has and the site does not is an
 *     open item: that is the webhook that never arrived.
 *   · The queue is an owned queue (lib/QueueOwners.php 'unapplied'): on Studio
 *     Today, in the daily staff list, late items escalate.
 */
declare(strict_types=1);

final class Reconcile
{
    public const OUTCOMES = [
        'applied'   => 'Applied by hand to the right account',
        'refunded'  => 'Refunded to the payer',
        'duplicate' => 'A duplicate of a charge already applied',
        'not_ours'  => 'Not this site’s charge (another product on the account)',
        'other'     => 'Other (say what)',
    ];
    /** Days back the daily sweep looks: yesterday and today, so a late webhook has a day to arrive. */
    public const SWEEP_DAYS = 2;
    /** For tests: replaces the Paystack list call. fn(string $from, string $to, int $page): array{ok:bool, data:list<array>, pages:int} */
    public static $fetch = null;

    public static function ensure(): void
    {
        static $done = false;
        if ($done) return;
        Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS unapplied_money (
          id           INTEGER PRIMARY KEY AUTOINCREMENT,
          reference    VARCHAR(191) NOT NULL DEFAULT '',
          source       VARCHAR(12) NOT NULL DEFAULT 'webhook',
          kind         VARCHAR(24) NOT NULL DEFAULT '',
          amount_kobo  INTEGER NOT NULL DEFAULT 0,
          currency     VARCHAR(8) NOT NULL DEFAULT 'NGN',
          email        VARCHAR(191) NOT NULL DEFAULT '',
          reason_code  VARCHAR(32) NOT NULL DEFAULT '',
          reason       VARCHAR(500) NOT NULL DEFAULT '',
          payload      TEXT,
          status       VARCHAR(10) NOT NULL DEFAULT 'open',
          outcome      VARCHAR(16) NOT NULL DEFAULT '',
          note         VARCHAR(500) NOT NULL DEFAULT '',
          resolved_by  VARCHAR(191) NOT NULL DEFAULT '',
          resolved_at  VARCHAR(19) NOT NULL DEFAULT '',
          seen         INTEGER NOT NULL DEFAULT 1,
          created_at   VARCHAR(19) NOT NULL DEFAULT '',
          last_seen_at VARCHAR(19) NOT NULL DEFAULT ''
        );
        CREATE UNIQUE INDEX IF NOT EXISTS idx_unapplied_ref ON unapplied_money (reference);
        CREATE INDEX IF NOT EXISTS idx_unapplied_status ON unapplied_money (status)");
        $done = true;
    }

    private static function now(): string { return gmdate('Y-m-d H:i:s'); }

    /** The parts of a charge a person needs to trace it, never card details. */
    private static function keep(array $tx): string
    {
        $meta = $tx['metadata'] ?? [];
        if (is_string($meta)) $meta = json_decode($meta, true) ?: [];
        $k = ['reference' => $tx['reference'] ?? '', 'amount' => $tx['amount'] ?? 0, 'currency' => $tx['currency'] ?? '', 'paid_at' => $tx['paid_at'] ?? ($tx['paidAt'] ?? ''),
              'channel' => $tx['channel'] ?? '', 'customer_email' => $tx['customer']['email'] ?? '', 'metadata' => is_array($meta) ? $meta : []];
        return mb_substr((string) json_encode($k, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 4000);
    }

    /**
     * A charge that was not applied. Returns the item id (new or existing).
     * An item already resolved is left resolved: a late redelivery does not reopen settled money.
     */
    public static function record(array $tx, string $kind, string $code, string $reason, string $source = 'webhook'): int
    {
        $ref = mb_substr(trim((string) ($tx['reference'] ?? '')), 0, 191);
        if ($ref === '') return 0;
        self::ensure();
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT id, status FROM unapplied_money WHERE reference = ?');
        $st->execute([$ref]);
        if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            if ((string) $row['status'] === 'open') {
                $pdo->prepare('UPDATE unapplied_money SET seen = seen + 1, last_seen_at = ?, reason_code = ?, reason = ? WHERE id = ?')
                    ->execute([self::now(), mb_substr($code, 0, 32), mb_substr($reason, 0, 500), (int) $row['id']]);
            }
            return (int) $row['id'];
        }
        $now = self::now();
        try {
            $pdo->prepare('INSERT INTO unapplied_money (reference, source, kind, amount_kobo, currency, email, reason_code, reason, payload, created_at, last_seen_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$ref, mb_substr($source, 0, 12), mb_substr($kind, 0, 24), (int) round((float) ($tx['amount'] ?? 0)), strtoupper(mb_substr((string) ($tx['currency'] ?? 'NGN'), 0, 8)),
                           mb_strtolower(mb_substr((string) ($tx['customer']['email'] ?? ''), 0, 191)), mb_substr($code, 0, 32), mb_substr($reason, 0, 500), self::keep($tx), $now, $now]);
        } catch (Throwable $e) {
            $st->execute([$ref]);   // another delivery inserted it a moment ago
            return (int) ($st->fetchColumn() ?: 0);
        }
        $id = (int) $pdo->lastInsertId();
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('payments', 'unapplied_recorded', $ref, 'Not applied (' . $code . '): ' . $reason . ' — ₦' . number_format(((int) round((float) ($tx['amount'] ?? 0))) / 100), null, 'gateway'); } catch (Throwable $e) {}
        }
        return $id;
    }

    /** The charge was applied after all: close its open item. */
    public static function settle(string $reference, string $by = 'gateway'): bool
    {
        $reference = trim($reference);
        if ($reference === '') return false;
        self::ensure();
        $st = Database::pdo()->prepare("UPDATE unapplied_money SET status = 'resolved', outcome = 'applied', note = 'Applied when the payment was delivered again.', resolved_by = ?, resolved_at = ? WHERE reference = ? AND status = 'open'");
        $st->execute([mb_substr($by, 0, 191), self::now(), mb_substr($reference, 0, 191)]);
        return $st->rowCount() > 0;
    }

    /** A person closes an item: an outcome and a reason, always. */
    public static function resolve(int $id, string $outcome, string $note, string $by): array
    {
        self::ensure();
        if (!isset(self::OUTCOMES[$outcome])) return ['ok' => false, 'error' => 'Choose what happened to the money.'];
        $note = trim($note);
        if (mb_strlen($note) < 10) return ['ok' => false, 'error' => 'Say what was done and where, in a sentence (at least 10 characters): the next person reads this, not your memory.'];
        $st = Database::pdo()->prepare("UPDATE unapplied_money SET status = 'resolved', outcome = ?, note = ?, resolved_by = ?, resolved_at = ? WHERE id = ? AND status = 'open'");
        $st->execute([$outcome, mb_substr($note, 0, 500), mb_substr($by, 0, 191), self::now(), $id]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'That item is not open (already resolved, or no such item).'];
        $r = self::get($id);
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('payments', 'unapplied_resolved', (string) ($r['reference'] ?? '#' . $id), self::OUTCOMES[$outcome] . ': ' . $note, null, $by, ['status' => ['from' => 'open', 'to' => 'resolved'], 'outcome' => ['from' => '', 'to' => $outcome]]); } catch (Throwable $e) {}
        }
        return ['ok' => true];
    }

    public static function get(int $id): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM unapplied_money WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? self::shape($r) : null;
    }

    private static function shape(array $r): array
    {
        return ['id' => (int) $r['id'], 'reference' => (string) $r['reference'], 'source' => (string) $r['source'], 'kind' => (string) $r['kind'],
                'amount_ngn' => round(((int) $r['amount_kobo']) / 100, 2), 'currency' => (string) $r['currency'], 'email' => (string) $r['email'],
                'reason_code' => (string) $r['reason_code'], 'reason' => (string) $r['reason'], 'status' => (string) $r['status'], 'outcome' => (string) $r['outcome'],
                'note' => (string) $r['note'], 'resolved_by' => (string) $r['resolved_by'], 'resolved_at' => (string) $r['resolved_at'],
                'seen' => (int) $r['seen'], 'created_at' => (string) $r['created_at'], 'last_seen_at' => (string) $r['last_seen_at']];
    }

    /** @param string $status 'open' | 'resolved' | 'all' */
    public static function list(string $status = 'open', int $limit = 200): array
    {
        self::ensure();
        $sql = 'SELECT * FROM unapplied_money' . ($status === 'all' ? '' : ' WHERE status = ?') . ' ORDER BY id DESC LIMIT ' . max(1, min(1000, $limit));
        $st = Database::pdo()->prepare($sql);
        $st->execute($status === 'all' ? [] : [$status === 'resolved' ? 'resolved' : 'open']);
        return array_map([self::class, 'shape'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** Open items: how many and how much, in naira. */
    public static function openTotals(): array
    {
        self::ensure();
        $r = Database::pdo()->query("SELECT COUNT(*) AS n, COALESCE(SUM(amount_kobo), 0) AS k FROM unapplied_money WHERE status = 'open'")->fetch(PDO::FETCH_ASSOC) ?: [];
        return ['count' => (int) ($r['n'] ?? 0), 'amount_ngn' => round(((int) ($r['k'] ?? 0)) / 100, 2)];
    }

    /* ══ The daily sweep ═════════════════════════════════════════════════════ */

    /** Does this site already hold this Paystack reference somewhere? */
    public static function known(string $ref): bool
    {
        if ($ref === '') return true;
        try {
            $st = Database::pdo()->prepare("SELECT 1 FROM payments WHERE reference = ? AND status = 'paid' LIMIT 1");
            $st->execute([$ref]);
            if ($st->fetchColumn()) return true;
        } catch (Throwable $e) { /* no payments table here */ }
        if (class_exists('Donations') && Donations::known($ref)) return true;
        if (class_exists('NgvLedger') && NgvLedger::paymentsByReference($ref)) return true;
        self::ensure();
        $st = Database::pdo()->prepare("SELECT status FROM unapplied_money WHERE reference = ?");
        $st->execute([$ref]);
        return $st->fetchColumn() !== false;   // already in the queue, open or explained
    }

    /** One page of Paystack's successful charges. */
    private static function fetch(string $from, string $to, int $page): array
    {
        if (is_callable(self::$fetch)) return (self::$fetch)($from, $to, $page);
        return Payments::paystackList($from, $to, $page);
    }

    /**
     * Compare Paystack's successful charges with what this site knows.
     * @return array{ok:bool, checked:int, new:int, error?:string}
     */
    public static function sweep(?int $now = null): array
    {
        $now = $now ?? time();
        $from = gmdate('Y-m-d', $now - (self::SWEEP_DAYS - 1) * 86400) . 'T00:00:00Z';
        $to = gmdate('Y-m-d', $now) . 'T23:59:59Z';
        $checked = 0; $new = 0; $page = 1; $pages = 1;
        do {
            $res = self::fetch($from, $to, $page);
            if (empty($res['ok'])) {
                $err = (string) ($res['error'] ?? 'Paystack did not answer');
                error_log('[reconcile] sweep: ' . $err);
                return ['ok' => false, 'checked' => $checked, 'new' => $new, 'error' => $err];
            }
            $pages = max(1, min(50, (int) ($res['pages'] ?? 1)));
            foreach ((array) ($res['data'] ?? []) as $tx) {
                if (!is_array($tx) || (string) ($tx['status'] ?? 'success') !== 'success') continue;
                $checked++;
                $ref = (string) ($tx['reference'] ?? '');
                if (self::known($ref)) continue;
                self::record($tx, 'unknown', 'not_found', 'Paystack has a successful charge this site has no record of: the webhook never arrived, or was refused.', 'sweep');
                $new++;
            }
            $page++;
        } while ($page <= $pages);
        if (class_exists('Database') && method_exists('Database', 'metaSet')) {
            try { Database::metaSet('reconcile_swept_at', gmdate('Y-m-d H:i:s', $now) . ' · ' . $checked . ' checked · ' . $new . ' new'); } catch (Throwable $e) {}
        }
        return ['ok' => true, 'checked' => $checked, 'new' => $new];
    }
}
