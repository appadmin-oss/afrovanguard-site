<?php
/**
 * lib/GivePlace.php — "give an amount, we place it".
 *
 * The /give page used to ask a donor to do the sorting: read every appeal,
 * every need, every item, decide which mattered most, and then buy whole
 * units of one thing. Most people want to give an amount and trust us with
 * the rest, and the research on giving pages says the same thing the
 * abandoned checkouts do — every decision before the button costs gifts.
 *
 * So this is the one place that answers "where does a naira do the most good
 * right now", in three parts:
 *
 *   queue()  every open target — today's and this week's needs on live
 *            appeals, and every priced item still short — in URGENCY order,
 *            each carrying what finishes it.
 *   plan()   an amount laid over that queue: what it buys, line by line,
 *            before anybody pays. The page shows this; Chioma quotes it.
 *   hold() / settle()
 *            the plan is held against the payment reference when the payment
 *            starts, and applied ONCE when the payment is verified — from
 *            Donations::storeIfNew(), which every verified gift passes
 *            through (record_donation, the webhook, a confirmed bank gift).
 *            Nothing is credited on the browser's say-so.
 *
 * WHAT THE BROWSER CANNOT DO. The page sends an amount and, at most, one
 * target key. It never sends lines: the server plans again from the amount,
 * so a donor cannot direct ₦100 at "finishes this ₦50,000 laptop". And the
 * amount settled is Paystack's verified amount, not the planned one: a
 * verified ₦4,000 against a ₦5,000 plan places ₦4,000.
 *
 * WHAT CHANGES BETWEEN PLAN AND PAYMENT. Somebody else can finish a target in
 * the minute the card form is open. settle() credits what still fits; in
 * "place" mode whatever no longer fits is placed again over the fresh queue,
 * in "only" mode (the donor chose this one thing) it stays with the gift's
 * campaign as unrestricted money rather than being moved to something the
 * donor did not pick. Either way it is never lost: the donation itself was
 * stored in full before any of this ran, and placement is bookkeeping on top.
 *
 * See docs/adr/0021-give-placement.md for why urgency is scored this way.
 */
declare(strict_types=1);

final class GivePlace
{
    /** Smallest amount that is placed. Below this a split is noise. */
    public const MIN_NGN = 100;
    /** Largest single placement. A gift above this is a conversation, not a split. */
    public const MAX_NGN = 50_000_000;
    /** "Nearly done" — a target this close to finished is the cheapest whole outcome on offer. */
    public const FINISH_NGN = 20_000;
    /** How many lines one placement may spread across. A ₦500 gift split eight ways helps nobody read the receipt. */
    public const MAX_LINES = 6;

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        try {
            $pdo = Database::pdo();
            Database::execSchema($pdo, self::ddl());
            Database::syncTablesFromDdl($pdo, self::ddl(), null, 'giveplace');
        } catch (Throwable $e) { error_log('[giveplace] schema: ' . $e->getMessage()); }
    }

    /** No semicolon inside a comment here: execSchema splits on them (see Appeals::ddl). */
    private static function ddl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS av_give_plans (
  reference   VARCHAR(80) NOT NULL PRIMARY KEY,
  mode        VARCHAR(8) NOT NULL DEFAULT 'place',
  only_key    VARCHAR(40) NOT NULL DEFAULT '',
  amount_ngn  INTEGER NOT NULL DEFAULT 0,
  lines_json  TEXT,
  campaign    VARCHAR(64) NOT NULL DEFAULT 'general',
  status      VARCHAR(12) NOT NULL DEFAULT 'held',
  paid_ngn    INTEGER NOT NULL DEFAULT 0,
  placed_ngn  INTEGER NOT NULL DEFAULT 0,
  created_at  VARCHAR(32) NOT NULL DEFAULT '',
  settled_at  VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE TABLE IF NOT EXISTS av_give_credits (
  id          INTEGER PRIMARY KEY AUTOINCREMENT,
  reference   VARCHAR(80) NOT NULL DEFAULT '',
  target      VARCHAR(40) NOT NULL DEFAULT '',
  title       VARCHAR(191) NOT NULL DEFAULT '',
  amount_ngn  INTEGER NOT NULL DEFAULT 0,
  created_at  VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_give_credit ON av_give_credits (reference, target);
CREATE INDEX IF NOT EXISTS idx_give_plan_status ON av_give_plans (status, created_at);
SQL;
    }

    private static function now(): string { return function_exists('av_now_tz') ? av_now_tz('Y-m-d H:i:s') : gmdate('Y-m-d H:i:s'); }

    /* ── the queue ───────────────────────────────────────────────────────── */

    /**
     * Every target money can go to right now, most urgent first.
     *
     * A target: key ('need:12' / 'item:7'), kind, id, title, what (a short
     * line of what it is), remaining (naira still to raise), total, progress
     * (0–100), unit_cost / unit_label for items, due ('today', 'this week',
     * 'open'), appeal (id, slug, title, url, urgent) or null for the standing
     * list, score, finish (true when it is close enough to name the figure
     * that finishes it).
     *
     * Only what a stranger can already see: needs on LIVE appeals, items on
     * the standing list or on a live appeal. A draft appeal's items are not a
     * place a gift can land.
     */
    public static function queue(int $limit = 60): array
    {
        $out = [];
        $live = [];
        foreach (Appeals::published(120) as $a) {
            if ((string) $a['status'] !== 'live') continue;
            $st = Appeals::state($a);
            $live[(int) $a['id']] = [
                'id' => (int) $a['id'], 'slug' => (string) $a['slug'], 'title' => (string) $a['title'],
                'url' => '/give/' . rawurlencode((string) $a['slug']) . '/',
                'urgent' => !empty($a['urgent']),
                'days_left' => ($st['days_left'] ?? null) !== null && empty($st['ended']) ? (int) $st['days_left'] : null,
            ];
        }

        foreach (Appeals::currentNeedsAll(40) as $n) {
            $aid = (int) $n['appeal']['id'];
            if (!isset($live[$aid]) || $n['status'] !== 'open' || !empty($n['lapsed'])) continue;
            $target = (int) $n['target_ngn'];
            if ($target <= 0) continue;                       // no figure, nothing to place against
            $remaining = max(0, $target - (int) $n['met_ngn']);
            if ($remaining <= 0) continue;
            $out[] = [
                'key' => 'need:' . (int) $n['id'], 'kind' => 'need', 'id' => (int) $n['id'],
                'title' => (string) $n['title'],
                'what' => ((int) $n['units_target'] > 0 && (string) $n['unit_label'] !== '')
                    ? number_format((int) $n['units_target']) . ' ' . (string) $n['unit_label'] : '',
                'remaining' => $remaining, 'total' => $target,
                'progress' => (int) min(100, floor(((int) $n['met_ngn']) / $target * 100)),
                'unit_cost' => (int) $n['unit_cost'], 'unit_label' => (string) $n['unit_label'],
                'due' => $n['cadence'] === 'daily' ? 'today' : ($n['cadence'] === 'weekly' ? 'this week' : 'open'),
                'appeal' => $live[$aid],
            ];
        }

        foreach (Appeals::items(['open_only' => 1, 'kind' => 'money', 'limit' => 300]) as $it) {
            $aid = (int) $it['appeal_id'];
            if ($aid !== 0 && !isset($live[$aid])) continue;
            if ((int) $it['unit_cost'] <= 0 || (int) $it['qty_needed'] <= 0) continue;   // "any number welcome" has no finish line to rank by
            $remaining = (int) $it['line_ngn'];
            if ($remaining <= 0) continue;
            $total = (int) $it['qty_needed'] * (int) $it['unit_cost'];
            $out[] = [
                'key' => 'item:' . (int) $it['id'], 'kind' => 'item', 'id' => (int) $it['id'],
                'title' => (string) $it['title'], 'what' => (string) ($it['category'] ?? ''),
                'remaining' => $remaining, 'total' => $total, 'progress' => (int) $it['pct'],
                'unit_cost' => (int) $it['unit_cost'],
                'unit_label' => trim((string) $it['unit_label']) !== '' ? (string) $it['unit_label'] : 'item',
                'qty_left' => (int) $it['qty_left'], 'next_ngn' => (int) $it['next_ngn'], 'slug' => (string) $it['slug'],
                'due' => 'open',
                'appeal' => $aid ? $live[$aid] : null,
            ];
        }

        foreach ($out as &$t) {
            $t['score']  = self::score($t);
            $t['finish'] = self::finishable($t);
        }
        unset($t);
        return array_slice(self::rank($out), 0, max(1, min(300, $limit)));
    }

    /**
     * How urgent a target is. Higher first. Pure, so the order is testable
     * without a database and explainable in one paragraph on the page:
     *
     *   what it is      today's need 100 · this week's 80 · a one-off need 60 · an item 40
     *   its appeal      marked urgent +25 · closing within a week +15
     *   how near done   close enough to finish (finishable) +10
     *
     * Time beats everything else on purpose: yesterday's lunch cannot still
     * be bought, and an item will still be wanted tomorrow.
     */
    public static function score(array $t): int
    {
        $s = match ((string) ($t['kind'] ?? '')) {
            'need' => match ((string) ($t['due'] ?? '')) { 'today' => 100, 'this week' => 80, default => 60 },
            default => 40,
        };
        $a = $t['appeal'] ?? null;
        if (is_array($a)) {
            if (!empty($a['urgent'])) $s += 25;
            if (($a['days_left'] ?? null) !== null && (int) $a['days_left'] <= 7) $s += 15;
        }
        if (self::finishable($t)) $s += 10;
        return $s;
    }

    /** Close enough to done that naming the finishing figure helps. */
    public static function finishable(array $t): bool
    {
        $rem = (int) ($t['remaining'] ?? 0);
        $tot = (int) ($t['total'] ?? 0);
        if ($rem <= 0) return false;
        return $rem <= self::FINISH_NGN || ($tot > 0 && $rem * 4 <= $tot);
    }

    /** Score, then the cheapest to finish, then the key — a stable order for equal scores. */
    public static function rank(array $targets): array
    {
        usort($targets, static function (array $x, array $y): int {
            return [(int) ($y['score'] ?? 0), (int) $x['remaining'], (string) $x['key']]
               <=> [(int) ($x['score'] ?? 0), (int) $y['remaining'], (string) $y['key']];
        });
        return $targets;
    }

    /** One target by key, from the live queue. */
    public static function target(string $key): ?array
    {
        if (!preg_match('/^(need|item):[1-9][0-9]{0,9}$/', $key)) return null;
        foreach (self::queue(300) as $t) if ($t['key'] === $key) return $t;
        return null;
    }

    /* ── the plan ────────────────────────────────────────────────────────── */

    /**
     * Lay an amount over the queue. `only` restricts it to one target (the
     * donor picked it); otherwise it fills the most urgent first, each up to
     * what it still needs, at most MAX_LINES lines.
     *
     * @return array{ok:bool, error?:string, amount:int, mode:string, only:string,
     *               lines:list<array>, placed:int, rest:int, campaign:string}
     */
    public static function plan(int $amount, array $opt = [], ?array $queue = null): array
    {
        $only = (string) ($opt['only'] ?? '');
        $mode = $only !== '' ? 'only' : 'place';
        $base = ['ok' => false, 'amount' => $amount, 'mode' => $mode, 'only' => $only, 'lines' => [], 'placed' => 0, 'rest' => 0, 'campaign' => 'general'];
        if ($amount < self::MIN_NGN) return ['error' => 'Give at least ' . Appeals::naira(self::MIN_NGN) . '.'] + $base;
        if ($amount > self::MAX_NGN) return ['error' => 'For a gift this size, talk to us first — we will place it with you.'] + $base;

        $queue ??= self::queue(300);
        if ($only !== '') {
            $queue = array_values(array_filter($queue, static fn(array $t): bool => $t['key'] === $only));
            if (!$queue) return ['error' => 'That one is already covered, or no longer open. Pick another, or let us place it.'] + $base;
        }

        $left = $amount; $lines = []; $appeals = [];
        foreach ($queue as $t) {
            if ($left <= 0 || count($lines) >= self::MAX_LINES) break;
            $give = min($left, (int) $t['remaining']);
            if ($give <= 0) continue;
            $lines[] = self::line($t, $give);
            $appeals[(int) ($t['appeal']['id'] ?? 0)] = (string) ($t['appeal']['slug'] ?? 'general');
            $left -= $give;
        }
        /* One appeal behind every line: the gift counts toward that appeal's
           total too. Lines across appeals, or the standing list: the general
           fund, which is where an unrestricted gift belongs. */
        $campaign = (count($appeals) === 1 && array_key_first($appeals) !== 0) ? (string) reset($appeals) : 'general';
        return ['ok' => true, 'amount' => $amount, 'mode' => $mode, 'only' => $only, 'lines' => $lines,
                'placed' => $amount - $left, 'rest' => $left, 'campaign' => $campaign];
    }

    /** One line of a plan, with the sentence that says what it does. */
    private static function line(array $t, int $give): array
    {
        $done = $give >= (int) $t['remaining'];
        if ($t['kind'] === 'item') {
            $unit = max(1, (int) $t['unit_cost']);
            $start = (int) ($t['next_ngn'] ?? 0) > 0 ? $unit - (int) $t['next_ngn'] : 0;   // money already toward the next one
            $whole = intdiv($start + $give, $unit);
            $label = (string) $t['unit_label'];
            $plural = static fn(int $n, string $w): string => $n . ' ' . ($n === 1 || preg_match('/s$/', $w) ? $w : $w . 's');
            $says = $done ? 'Finishes ' . (string) $t['title']
                : ($whole > 0 ? 'Covers ' . $plural($whole, $label) : Appeals::naira($give) . ' toward the next ' . $label);
        } else {
            $says = $done ? 'Finishes ' . ($t['due'] === 'today' ? "today's" : ($t['due'] === 'this week' ? "this week's" : 'the')) . ' need'
                : Appeals::naira($give) . ' of the ' . Appeals::naira((int) $t['remaining']) . ' still needed ' . ($t['due'] === 'open' ? '' : $t['due']);
        }
        return [
            'key' => (string) $t['key'], 'kind' => (string) $t['kind'], 'title' => (string) $t['title'],
            'amount' => $give, 'finishes' => $done, 'says' => trim($says),
            'for' => is_array($t['appeal'] ?? null) ? (string) $t['appeal']['title'] : '',
        ];
    }

    /* ── hold and settle ─────────────────────────────────────────────────── */

    /** Keep a plan against the payment reference it belongs to. Idempotent per reference. */
    public static function hold(string $ref, array $plan): bool
    {
        self::ensure();
        if ($ref === '' || empty($plan['ok'])) return false;
        try {
            Database::pdo()->prepare(Database::insertIgnore('av_give_plans',
                ['reference', 'mode', 'only_key', 'amount_ngn', 'lines_json', 'campaign', 'status', 'created_at']))
                ->execute([mb_substr($ref, 0, 80), (string) $plan['mode'], mb_substr((string) $plan['only'], 0, 40), (int) $plan['amount'],
                           json_encode($plan['lines'], JSON_UNESCAPED_UNICODE), mb_substr((string) $plan['campaign'], 0, 64), 'held', self::now()]);
            return true;
        } catch (Throwable $e) { error_log('[giveplace] hold: ' . $e->getMessage()); return false; }
    }

    /** The held plan for a reference, or null. */
    public static function held(string $ref): ?array
    {
        self::ensure();
        try {
            $st = Database::pdo()->prepare('SELECT * FROM av_give_plans WHERE reference = ?');
            $st->execute([$ref]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) return null;
            $r['lines'] = json_decode((string) ($r['lines_json'] ?? '[]'), true) ?: [];
            return $r;
        } catch (Throwable $e) { return null; }
    }

    /**
     * Apply a held plan to VERIFIED money. Called by Donations::storeIfNew()
     * only when the donation was new, and claims the plan first, so a webhook
     * and a record_donation racing for the same reference place it once.
     *
     * @return array{ok:bool, placed?:int, credits?:list<array>, error?:string}
     */
    public static function settle(string $ref, float $paid, string $currency): array
    {
        self::ensure();
        $p = self::held($ref);
        if (!$p) return ['ok' => false, 'error' => 'No plan for that reference.'];
        $pdo = Database::pdo();
        $claim = $pdo->prepare("UPDATE av_give_plans SET status = 'settling' WHERE reference = ? AND status = 'held'");
        $claim->execute([$ref]);
        if ($claim->rowCount() !== 1) return ['ok' => false, 'error' => 'Already settled.'];

        $money = (int) floor($paid);
        if (strtoupper($currency) !== 'NGN' || $money <= 0) {
            /* Placement is in naira. A dollar gift is still a gift — stored in
               full by the caller — it is just not split. */
            $pdo->prepare("UPDATE av_give_plans SET status = 'skipped', paid_ngn = ?, settled_at = ? WHERE reference = ?")
                ->execute([max(0, $money), self::now(), $ref]);
            return ['ok' => true, 'placed' => 0, 'credits' => []];
        }

        $left = $money; $credits = [];
        foreach ((array) $p['lines'] as $ln) {
            if ($left <= 0) break;
            $want = min($left, (int) ($ln['amount'] ?? 0));
            if ($want <= 0) continue;
            $got = self::credit((string) ($ln['key'] ?? ''), $want, $ref, (string) ($ln['title'] ?? ''));
            if ($got > 0) { $credits[] = ['key' => (string) $ln['key'], 'title' => (string) $ln['title'], 'amount' => $got]; $left -= $got; }
        }
        /* The rest: more paid than planned can't happen through init_payment,
           but what was planned for a target somebody finished in the meantime
           can. In "place" mode it goes to the next most urgent thing. */
        if ($left >= self::MIN_NGN && (string) $p['mode'] === 'place') {
            $again = self::plan($left);
            foreach ($again['lines'] as $ln) {
                if ($left <= 0) break;
                $got = self::credit((string) $ln['key'], min($left, (int) $ln['amount']), $ref, (string) $ln['title']);
                if ($got > 0) { $credits[] = ['key' => (string) $ln['key'], 'title' => (string) $ln['title'], 'amount' => $got]; $left -= $got; }
            }
        }
        $placed = $money - $left;
        $pdo->prepare("UPDATE av_give_plans SET status = 'settled', paid_ngn = ?, placed_ngn = ?, settled_at = ? WHERE reference = ?")
            ->execute([$money, $placed, self::now(), $ref]);
        try {
            if (class_exists('AdminAudit')) {
                AdminAudit::log('give', 'place_settle', $ref,
                    Appeals::naira($placed) . ' placed of ' . Appeals::naira($money) . ' across ' . count($credits) . ' target(s)', null, 'payment');
            }
        } catch (Throwable $e) { /* best effort */ }
        return ['ok' => true, 'placed' => $placed, 'credits' => $credits];
    }

    /**
     * Credit one target, once per reference. The credit row is written
     * FIRST, under its unique (reference, target) key: a second settle for the
     * same reference cannot get past it even if the plan's own claim failed.
     */
    private static function credit(string $key, int $naira, string $ref, string $title): int
    {
        if (!preg_match('/^(need|item):([1-9][0-9]*)$/', $key, $m) || $naira <= 0) return 0;
        $pdo = Database::pdo();
        $ins = $pdo->prepare(Database::insertIgnore('av_give_credits', ['reference', 'target', 'title', 'amount_ngn', 'created_at']));
        $ins->execute([mb_substr($ref, 0, 80), $key, mb_substr($title, 0, 191), 0, self::now()]);
        if ($ins->rowCount() !== 1) return 0;
        $r = $m[1] === 'item' ? Appeals::creditItem((int) $m[2], $naira) : Appeals::creditNeed((int) $m[2], $naira);
        $got = !empty($r['ok']) ? (int) ($r['taken'] ?? 0) : 0;
        if ($got > 0) {
            $pdo->prepare('UPDATE av_give_credits SET amount_ngn = ? WHERE reference = ? AND target = ?')->execute([$got, $ref, $key]);
        } else {
            $pdo->prepare('DELETE FROM av_give_credits WHERE reference = ? AND target = ? AND amount_ngn = 0')->execute([$ref, $key]);
        }
        return $got;
    }

    /** What one gift was placed on, for the thank-you and the receipt. */
    public static function credits(string $ref): array
    {
        self::ensure();
        try {
            $st = Database::pdo()->prepare('SELECT target, title, amount_ngn FROM av_give_credits WHERE reference = ? AND amount_ngn > 0 ORDER BY id');
            $st->execute([$ref]);
            return array_map(static fn(array $r): array => ['key' => (string) $r['target'], 'title' => (string) $r['title'], 'amount' => (int) $r['amount_ngn']],
                $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
        } catch (Throwable $e) { return []; }
    }
}
