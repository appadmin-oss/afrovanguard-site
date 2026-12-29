<?php
/**
 * lib/OfflinePayments.php — money paid outside the gateway (bank transfer,
 * cash, POS, deposit), credited only once its receipt has been VERIFIED.
 *
 * Until this, an offline payment was whatever somebody typed: the office
 * recorded "₦12,000 by transfer" and the account said paid. Nothing checked
 * that the money existed, that it went to Afrovanguard, that it was the amount
 * claimed, or that the same receipt had not been used before. And a member
 * with no card and no gateway was told to "contact us".
 *
 * Now every offline payment arrives with EVIDENCE — a photo or PDF of the
 * receipt, transfer slip or bank alert — and is held until it is verified:
 *
 *   submit → store the evidence privately (never in the web root)
 *          → READ it: Gemini vision extracts what the receipt says
 *            (amount, date, reference, payee, payer, bank, signs of editing)
 *          → CHECK it here, in code, against the claim — the model reads,
 *            it does not decide
 *          → every check passes: the payment is CHECKED, not credited. A
 *            member of staff (an admin) confirms the money arrived — the bank
 *            statement or alert on the account — and only then is it credited
 *            (dues: Membership::grant · NGV: NgvLedger::payOnline, idempotent
 *            on the reference). An image is evidence about money, not money:
 *            a convincing forged alert passes every check a reader can make.
 *            There is no switch to credit on the checks alone: one person's
 *            photo is never enough (docs/enforcement.md, phase 6).
 *          → one receipt credits once: its reference is claimed in a table
 *            with a unique key at the moment of crediting, so two photos of
 *            one receipt, or two staff confirming at once, cannot both pay
 *
 * THE CHECKS, each named in the result when it fails:
 *   evidence      it is a payment receipt at all
 *   amount        the amount on it is the amount claimed, to the naira
 *   payee         the money went to Afrovanguard — a configured account
 *                 number, or the organisation's name as payee
 *   date          it has a date, not in the future, not older than
 *                 AV_OFFLINE_MAX_AGE_DAYS (default 60), and within three days
 *                 of the date the payer gave
 *   reference     the reference on it matches the one given, if one was
 *   reused        neither this file nor the receipt's own reference has
 *                 credited money before
 *   tampering     the model saw no sign of editing
 *   confidence    the model's own reading is not "low"
 *
 * A payment that fails is HELD, not lost: it says why, the payer can upload
 * better evidence, staff can reject it. A Super Admin can approve one the
 * checks did not pass — when the reader is unavailable, or wrong — but only
 * with a written reason, and the approval says so for ever.
 *
 * PAYSTACK FIRST. Money is paid through Paystack, where the gateway itself
 * says it arrived. Offline is the EXCEPTION: nothing is taken offline for a
 * member until a Super Admin opens an exception for them — for one purpose,
 * with a written reason the member reads, for EXCEPTION_DAYS. Never on their
 * own account. The receipt then goes through every check above, and an admin
 * who did not open the exception confirms the money arrived. The exception
 * closes when a payment under it is credited; a rejected receipt can be sent
 * again while it is open.
 *
 * Config: AV_OFFLINE_PAYEE_NAMES (comma list, default "Afrovanguard"),
 *         AV_OFFLINE_ACCOUNTS (comma list of account numbers),
 *         AV_OFFLINE_MAX_AGE_DAYS. An admin always confirms the money arrived.
 */
declare(strict_types=1);

final class OfflinePayments
{
    public const METHODS = ['transfer', 'cash', 'pos', 'deposit', 'cheque', 'other'];
    public const PURPOSES = ['dues', 'ngv'];
    public const MAX_BYTES = 8 * 1024 * 1024;
    public const EXCEPTION_DAYS = 30;
    public const EXCEPTION_REASON_MIN = 10;
    public const MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif', 'application/pdf'];
    private const EXT = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/heic' => 'heic', 'image/heif' => 'heif', 'application/pdf' => 'pdf'];

    /** Tests replace the reader; production uses Gemini. fn(string $bytes, string $mime): array{ok:bool, data?:array, error?:string} */
    public static $reader = null;
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS offline_payments (
            id             INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id        INTEGER NOT NULL,
            purpose        VARCHAR(8) NOT NULL DEFAULT 'dues',
            months         INTEGER NOT NULL DEFAULT 0,
            line           VARCHAR(16) NOT NULL DEFAULT '',
            period         VARCHAR(40) NOT NULL DEFAULT '',
            amount_ngn     INTEGER NOT NULL DEFAULT 0,
            method         VARCHAR(16) NOT NULL DEFAULT '',
            reference      VARCHAR(80) NOT NULL DEFAULT '',
            paid_on        VARCHAR(10) NOT NULL DEFAULT '',
            evidence_file  VARCHAR(120) NOT NULL DEFAULT '',
            evidence_hash  VARCHAR(64) NOT NULL DEFAULT '',
            evidence_mime  VARCHAR(40) NOT NULL DEFAULT '',
            status         VARCHAR(12) NOT NULL DEFAULT 'pending',
            reading        TEXT,
            checks         TEXT,
            receipt_ref    VARCHAR(80) NOT NULL DEFAULT '',
            credited_ref   VARCHAR(80) NOT NULL DEFAULT '',
            submitted_by   VARCHAR(191) NOT NULL DEFAULT '',
            via            VARCHAR(8) NOT NULL DEFAULT 'member',
            decided_by     VARCHAR(191) NOT NULL DEFAULT '',
            decided_at     VARCHAR(32) NOT NULL DEFAULT '',
            decision_note  VARCHAR(500) NOT NULL DEFAULT '',
            created_at     VARCHAR(32) NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_offpay_user ON offline_payments (user_id, id);
        CREATE INDEX IF NOT EXISTS idx_offpay_status ON offline_payments (status);
        CREATE INDEX IF NOT EXISTS idx_offpay_hash ON offline_payments (evidence_hash);
        CREATE TABLE IF NOT EXISTS offline_receipt_claims (
            receipt_ref  VARCHAR(80) NOT NULL PRIMARY KEY,
            payment_id   INTEGER NOT NULL,
            created_at   VARCHAR(32) NOT NULL DEFAULT ''
        );
        CREATE TABLE IF NOT EXISTS offline_exceptions (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id     INTEGER NOT NULL,
            purpose     VARCHAR(8) NOT NULL DEFAULT 'dues',
            reason      VARCHAR(500) NOT NULL DEFAULT '',
            granted_by  VARCHAR(191) NOT NULL DEFAULT '',
            granted_at  VARCHAR(32) NOT NULL DEFAULT '',
            expires_at  VARCHAR(32) NOT NULL DEFAULT '',
            status      VARCHAR(10) NOT NULL DEFAULT 'open',
            payment_id  INTEGER NOT NULL DEFAULT 0,
            closed_by   VARCHAR(191) NOT NULL DEFAULT '',
            closed_at   VARCHAR(32) NOT NULL DEFAULT '',
            close_note  VARCHAR(500) NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_offex_user ON offline_exceptions (user_id, purpose, status)");
        try {
            if (!Database::columnExists('offline_payments', 'exception_id'))
                Database::pdo()->exec('ALTER TABLE offline_payments ADD COLUMN exception_id INTEGER NOT NULL DEFAULT 0');
        } catch (Throwable $e) { error_log('[offline] exception column: ' . $e->getMessage()); }
    }

    /* ══ Paystack first: the offline exception ══════════════════════════════ */

    /**
     * Open offline payment for one member, for one purpose. A Super Admin's
     * alone, never on their own account, with a reason the member reads.
     * One open exception per member and purpose: asking again returns it.
     */
    public static function grantException(int $userId, string $purpose, string $reason, string $by, string $studioRole): array
    {
        self::ensure();
        if ($studioRole !== 'superadmin') return ['ok' => false, 'code' => 'superadmin_only', 'error' => 'Only a Super Admin opens offline payment for a member.'];
        if (!in_array($purpose, self::PURPOSES, true)) return ['ok' => false, 'error' => 'Say what the payment is for: ' . implode(' or ', self::PURPOSES) . '.'];
        $st = Database::pdo()->prepare('SELECT id FROM lms_users WHERE id = ?'); $st->execute([$userId]);
        if ($userId <= 0 || !$st->fetchColumn()) return ['ok' => false, 'error' => 'No such account.'];
        if (self::isPayer($userId, $by) && !AdminRoles::alone($by, 'money', 'Opened offline payment (' . $purpose . ') on their own account', 'user:' . $userId)) return ['ok' => false, 'code' => 'own_account', 'error' => 'This is your own account. Pay through Paystack, or ask another Super Admin.'];
        $reason = mb_substr(trim($reason), 0, 500);
        if (mb_strlen($reason) < self::EXCEPTION_REASON_MIN) return ['ok' => false, 'code' => 'reason_required', 'error' => 'Write down why this member cannot pay through Paystack (at least ' . self::EXCEPTION_REASON_MIN . ' characters). They are shown it.'];
        if ($open = self::openException($userId, $purpose)) return ['ok' => true, 'unchanged' => true, 'exception' => $open];
        $now = self::now();
        $until = gmdate('Y-m-d H:i:s', time() + self::EXCEPTION_DAYS * 86400);
        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO offline_exceptions (user_id, purpose, reason, granted_by, granted_at, expires_at, status) VALUES (?,?,?,?,?,?,?)')
            ->execute([$userId, $purpose, $reason, mb_substr($by, 0, 191), $now, $until, 'open']);
        $id = (int) $pdo->lastInsertId();
        self::audit('offline.exception', $userId, 'Exception #' . $id . ' opened for ' . $purpose . ' until ' . substr($until, 0, 10) . ' · ' . $reason, $by);
        self::tellMember($userId, 'You may pay offline', 'Your ' . ($purpose === 'dues' ? 'membership dues' : 'NGV account') . ' can be paid by transfer, cash or POS until '
            . substr($until, 0, 10) . ', because: ' . $reason . ' Send the receipt with the payment; it is checked and confirmed before it is credited. Paying through Paystack still works.', 'offex:' . $id);
        return ['ok' => true, 'exception' => self::exception($id)];
    }

    /** Close an open exception before it is used. A Super Admin's, with a reason. */
    public static function revokeException(int $id, string $reason, string $by, string $studioRole): array
    {
        self::ensure();
        if ($studioRole !== 'superadmin') return ['ok' => false, 'code' => 'superadmin_only', 'error' => 'Only a Super Admin closes an offline exception.'];
        $ex = self::exception($id);
        if (!$ex || $ex['status'] !== 'open') return ['ok' => false, 'error' => 'No open exception by that number.'];
        $reason = mb_substr(trim($reason), 0, 500);
        if (mb_strlen($reason) < self::EXCEPTION_REASON_MIN) return ['ok' => false, 'code' => 'reason_required', 'error' => 'Say why it is being closed (at least ' . self::EXCEPTION_REASON_MIN . ' characters).'];
        Database::pdo()->prepare("UPDATE offline_exceptions SET status = 'revoked', closed_by = ?, closed_at = ?, close_note = ? WHERE id = ? AND status = 'open'")
            ->execute([mb_substr($by, 0, 191), self::now(), $reason, $id]);
        self::audit('offline.exception_closed', (int) $ex['user_id'], 'Exception #' . $id . ' closed · ' . $reason, $by);
        return ['ok' => true, 'exception' => self::exception($id)];
    }

    /** The open, unexpired exception for this member and purpose, or null. */
    public static function openException(int $userId, string $purpose): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM offline_exceptions WHERE user_id = ? AND purpose = ? AND status = 'open' AND expires_at > ? ORDER BY id DESC LIMIT 1");
        $st->execute([$userId, $purpose, self::now()]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    public static function exception(int $id): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM offline_exceptions WHERE id = ?'); $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /** Exceptions, newest first: one member's, or everybody's. */
    public static function exceptions(int $userId = 0, int $limit = 200): array
    {
        self::ensure();
        $w = $userId > 0 ? 'WHERE e.user_id = ?' : '';
        $st = Database::pdo()->prepare("SELECT e.*, u.name, u.email FROM offline_exceptions e LEFT JOIN lms_users u ON u.id = e.user_id $w ORDER BY e.id DESC LIMIT " . max(1, min(500, $limit)));
        $st->execute($userId > 0 ? [$userId] : []);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function tellMember(int $userId, string $title, string $body, string $key): void
    {
        if (!class_exists('Notifications')) return;
        try { Notifications::push($userId, 'payment', $title, mb_substr($body, 0, 590), '/portal/', $key); }
        catch (Throwable $e) { error_log('[offline] notify: ' . $e->getMessage()); }
    }


    private static function now(): string { return gmdate('Y-m-d H:i:s'); }
    private static function cfg(string $k, string $def = ''): string
    {
        if (class_exists('Config') && Config::has($k)) return Config::str($k, $def);
        $v = getenv($k); return $v === false || $v === '' ? $def : (string) $v;
    }
    public static function payeeNames(): array { return array_values(array_filter(array_map(static fn($x) => strtolower(trim($x)), explode(',', self::cfg('AV_OFFLINE_PAYEE_NAMES', 'Afrovanguard'))))); }
    public static function accounts(): array { return array_values(array_filter(array_map(static fn($x) => preg_replace('/\D/', '', $x), explode(',', self::cfg('AV_OFFLINE_ACCOUNTS', ''))))); }
    public static function maxAgeDays(): int { return max(1, (int) self::cfg('AV_OFFLINE_MAX_AGE_DAYS', '60')); }

    /** What dues for N months cost, the same prices the checkout charges. */
    public static function duesPrice(int $months): int
    {
        return Membership::price($months);
    }

    /* ══ Submitting ═════════════════════════════════════════════════════════ */

    /**
     * A claim and its evidence. Validated, stored, read and checked at once;
     * checked if it passes, and credited once staff confirm the money arrived.
     *
     * $claim: purpose (dues|ngv), months (dues), amount_ngn, method, reference, paid_on
     * $via:   'member' (the payer) or 'staff' (the office, on their behalf)
     */
    public static function submit(int $userId, array $claim, string $bytes, string $mime, string $by, string $via = 'member'): array
    {
        self::ensure();
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT id, email FROM lms_users WHERE id = ?'); $st->execute([$userId]);
        if (!$st->fetch()) return ['ok' => false, 'error' => 'No such account.'];

        /* The office records a payment FOR somebody. Their own goes in from the
           portal as a member's ($via 'member'), where it is checked the same
           way — what is refused here is signing your own money in as staff,
           the half of the rule the override at the other end also keeps. */
        if ($via === 'staff' && self::isPayer($userId, $by) && !AdminRoles::alone($by, 'money', 'Recorded an offline payment to their own account as staff', 'user:' . $userId)) {
            return ['ok' => false, 'code' => 'own_account', 'error' => 'This is your own account. Send your payment from the portal, or let another member of staff record it.'];
        }

        $purpose = (string) ($claim['purpose'] ?? 'dues');
        if (!in_array($purpose, self::PURPOSES, true)) return ['ok' => false, 'error' => 'Say what the payment is for.'];
        /* Paystack first: offline only under an exception a Super Admin opened. */
        $ex = self::openException($userId, $purpose);
        if (!$ex) return ['ok' => false, 'code' => 'paystack_first', 'error' => 'Payments are made through Paystack. Paying offline needs an exception, which a Super Admin opens for a member with a written reason.'];
        $amount = (int) round((float) ($claim['amount_ngn'] ?? 0));
        if ($amount <= 0) return ['ok' => false, 'error' => 'Give the amount you paid.'];
        $method = strtolower(trim((string) ($claim['method'] ?? '')));
        if (!in_array($method, self::METHODS, true)) return ['ok' => false, 'error' => 'Say how it was paid: ' . implode(', ', self::METHODS) . '.'];
        $months = 0;
        if ($purpose === 'dues') {
            $months = (int) ($claim['months'] ?? 12);
            if ($months < 1 || $months > Membership::MAX_MONTHS) return ['ok' => false, 'error' => 'Dues are for between 1 and ' . Membership::MAX_MONTHS . ' months.'];
            $price = self::duesPrice($months);
            if ($amount < $price) return ['ok' => false, 'code' => 'short', 'error' => $months . ' month' . ($months === 1 ? '' : 's') . ' of dues is ₦' . number_format($price) . '. This says ₦' . number_format($amount) . '.'];
        } elseif (!NgvMember::participant($userId) && !self::onTheNgvLedger($userId)) {
            /* A fine can be issued to any active member, NGV or not, and it
               sits on the NGV ledger like every other charge — so the money
               that settles it comes in this way too. Somebody with nothing on
               that ledger and no participant row has nothing to pay here. */
            return ['ok' => false, 'error' => 'NGV payments are for NextGen Vanguard participants, or a member with something owing on the NGV account.'];
        }
        /* NGV: the office may name the line it pays (the console's per-line
           record); a payer's own payment is allocated oldest-debt-first. */
        $line = $purpose === 'ngv' ? (string) ($claim['line'] ?? '') : '';
        if ($line !== '' && !in_array($line, NgvLedger::CREDIT_LINES, true)) return ['ok' => false, 'error' => 'Unknown account line.'];
        $period = mb_substr(trim((string) ($claim['period'] ?? '')), 0, 40);
        $paidOn = trim((string) ($claim['paid_on'] ?? ''));
        if ($paidOn !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $paidOn) || $paidOn > gmdate('Y-m-d', time() + 86400))) return ['ok' => false, 'error' => 'The day you paid is a date, today or earlier.'];
        $reference = mb_substr(trim((string) ($claim['reference'] ?? '')), 0, 80);

        /* The evidence. */
        if ($no = self::evidenceProblem($bytes, $mime)) return $no;
        $mime = strtolower(trim($mime));
        $hash = hash('sha256', $bytes);

        $file = 'offline-' . substr($hash, 0, 24) . '.' . self::EXT[$mime];
        $path = av_private_path($file);
        if (@file_put_contents($path, $bytes) === false) return ['ok' => false, 'error' => 'The evidence could not be stored. Try again.'];
        @chmod($path, 0600);

        $pdo->prepare('INSERT INTO offline_payments (user_id, purpose, months, line, period, amount_ngn, method, reference, paid_on, evidence_file, evidence_hash, evidence_mime, status, submitted_by, via, exception_id, created_at)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$userId, $purpose, $months, $line, $period, $amount, $method, $reference, $paidOn, $file, $hash, $mime, 'pending', mb_substr($by, 0, 191), $via === 'staff' ? 'staff' : 'member', (int) $ex['id'], self::now()]);
        $id = (int) $pdo->lastInsertId();
        self::audit('offline.submit', $userId, '#' . $id . ' · ₦' . number_format($amount) . ' by ' . $method . ' for ' . ($purpose === 'dues' ? $months . ' months of dues' : 'NGV'), $by);
        return self::verify($id, $by);
    }

    /**
     * Why this file cannot be taken as evidence, or null if it can. Asked by
     * submit(), and by the registration desk BEFORE it enrols anybody, so a bad
     * receipt is refused while it can still be fixed rather than after.
     */
    public static function evidenceProblem(string $bytes, string $mime): ?array
    {
        self::ensure();
        if ($bytes === '') return ['ok' => false, 'code' => 'evidence_required', 'error' => 'Upload the receipt, transfer slip or bank alert. An offline payment is credited only once its evidence is checked.'];
        if (strlen($bytes) > self::MAX_BYTES) return ['ok' => false, 'error' => 'That file is larger than 8 MB. A photo or PDF of the receipt is enough.'];
        if (!in_array(strtolower(trim($mime)), self::MIMES, true)) return ['ok' => false, 'error' => 'The evidence is a photo (JPEG, PNG, WebP, HEIC) or a PDF.'];
        $st = Database::pdo()->prepare("SELECT id, status FROM offline_payments WHERE evidence_hash = ? AND status <> 'rejected' LIMIT 1");
        $st->execute([hash('sha256', $bytes)]);
        if ($prev = $st->fetch(PDO::FETCH_ASSOC)) return ['ok' => false, 'code' => 'duplicate_evidence', 'error' => 'This receipt has already been submitted (payment #' . $prev['id'] . ', ' . $prev['status'] . '). One receipt pays once.'];
        return null;
    }

    /** Anything charged to this member on the NGV ledger — a fine, usually. */
    private static function onTheNgvLedger(int $userId): bool
    {
        try {
            $st = NgvDb::pdo()->prepare('SELECT 1 FROM ngv_charges WHERE member_id = ? AND voided = 0 LIMIT 1');
            $st->execute([$userId]);
            return (bool) $st->fetchColumn();
        } catch (Throwable $e) { error_log('[offline] ngv ledger check: ' . $e->getMessage()); return false; }
    }

    /* ══ Reading and checking ═══════════════════════════════════════════════ */

    private const PROMPT = "You are reading a photo or scan of PAYMENT EVIDENCE: a bank transfer receipt, a deposit slip, a POS slip, a bank SMS/app alert, or a cash receipt.\n"
        . "Report ONLY what is visibly on it. Do not guess, do not fill in, do not judge whether it should be accepted.\n"
        . "Return STRICT JSON, no prose, with exactly these keys:\n"
        . "{\"is_payment_evidence\": true|false, \"amount\": number|null (in naira, no symbols), \"currency\": \"NGN\"|string|null,\n"
        . " \"date\": \"YYYY-MM-DD\"|null, \"reference\": string|null (transaction/session/receipt number), \"payee_name\": string|null,\n"
        . " \"payee_account\": string|null (digits), \"payer_name\": string|null, \"bank\": string|null, \"status\": \"successful\"|\"pending\"|\"failed\"|null,\n"
        . " \"tampering_signs\": [string] (visible signs of editing: mismatched fonts, overwritten digits, cropped totals; empty if none),\n"
        . " \"confidence\": \"high\"|\"medium\"|\"low\" (how legible and complete the evidence is)}";

    /** What the receipt says, from the reader. */
    public static function read(string $bytes, string $mime): array
    {
        if (is_callable(self::$reader)) return (self::$reader)($bytes, $mime);
        if (!class_exists('Gemini') || !Gemini::configured()) return ['ok' => false, 'error' => 'Receipt reading is unavailable (Gemini is not configured).'];
        $r = Gemini::generate(self::PROMPT, ['temperature' => 0.0, 'max_tokens' => 800,
            'parts' => [['inline_data' => ['mime_type' => $mime === 'image/heif' ? 'image/heic' : $mime, 'data' => base64_encode($bytes)]]]]);
        if (empty($r['ok'])) return ['ok' => false, 'error' => 'The receipt could not be read: ' . ($r['error'] ?? 'no answer')];
        $txt = trim((string) $r['text']);
        $txt = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $txt) ?? $txt;
        $d = json_decode($txt, true);
        if (!is_array($d) && preg_match('/\{.*\}/s', $txt, $m)) $d = json_decode($m[0], true);
        return is_array($d) ? ['ok' => true, 'data' => $d] : ['ok' => false, 'error' => 'The reader did not return a readable answer.'];
    }

    /**
     * Compare what the receipt says with what was claimed. Pure: the reading
     * and the claim in, every check's verdict out. $usedRefs is the set of
     * receipt references that have already credited money.
     */
    public static function check(array $claim, array $reading, array $usedRefs = [], bool $alsoChecked = true): array
    {
        $c = [];
        $norm = static fn($s) => strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $s) ?? '');
        $c['evidence'] = !empty($reading['is_payment_evidence']) && strtolower((string) ($reading['status'] ?? 'successful')) !== 'failed'
            ? null : 'This does not look like evidence of a completed payment.';
        $amt = isset($reading['amount']) && is_numeric($reading['amount']) ? (float) $reading['amount'] : null;
        $cur = strtoupper((string) ($reading['currency'] ?? 'NGN'));
        $c['amount'] = $amt === null ? 'No amount could be read on it.'
            : ($cur !== '' && $cur !== 'NGN' && $cur !== '₦' ? 'It is in ' . $cur . ', not naira.'
            : ((int) round($amt) !== (int) $claim['amount_ngn'] ? 'It shows ₦' . number_format($amt) . ', not the ₦' . number_format((int) $claim['amount_ngn']) . ' claimed.' : null));

        $names = self::payeeNames(); $accts = self::accounts();
        $pn = strtolower((string) ($reading['payee_name'] ?? '')); $pa = preg_replace('/\D/', '', (string) ($reading['payee_account'] ?? '')) ?? '';
        $nameOk = $pn !== '' && (bool) array_filter($names, static fn($n) => str_contains($pn, $n));
        $acctOk = $pa !== '' && (bool) array_filter($accts, static fn($a) => strlen($a) >= 6 && (str_ends_with($pa, substr($a, -6)) || str_ends_with($a, $pa) && strlen($pa) >= 6));   // a masked "****5678" names thousands of accounts
        $c['payee'] = ($nameOk || $acctOk) ? null
            : 'It does not show the money going to Afrovanguard' . ($pn !== '' ? ' (payee: ' . $reading['payee_name'] . ')' : '') . '.';

        $day = (string) ($reading['date'] ?? '');
        $ts = preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) ? strtotime($day . ' 12:00 UTC') : false;
        if (!$ts) $c['date'] = 'No date could be read on it.';
        elseif ($ts > time() + 86400) $c['date'] = 'Its date, ' . $day . ', is in the future.';
        elseif ($ts < time() - self::maxAgeDays() * 86400) $c['date'] = 'It is dated ' . $day . ' — older than ' . self::maxAgeDays() . ' days.';
        elseif (($claim['paid_on'] ?? '') !== '' && abs($ts - strtotime($claim['paid_on'] . ' 12:00 UTC')) > 3 * 86400) $c['date'] = 'It is dated ' . $day . ', not ' . $claim['paid_on'] . ' as given.';
        else $c['date'] = null;

        $rr = $norm($reading['reference'] ?? '');
        $c['reference'] = ($claim['reference'] ?? '') !== '' && $rr !== '' && !str_contains($rr, $norm($claim['reference'])) && !str_contains($norm($claim['reference']), $rr)
            ? 'Its reference is ' . $reading['reference'] . ', not ' . $claim['reference'] . '.' : null;
        $c['reused'] = $rr !== '' && in_array($rr, $usedRefs, true) ? 'A payment with this receipt\'s reference (' . $reading['reference'] . ') has already been sent in or credited.' : null;
        /* No reference could be read: the file hash catches the same file,
           but a re-photographed or re-saved copy of one receipt is a different
           file. The same member, the same amount, the same day, already
           credited, is that copy until a person says otherwise. */
        if ($c['reused'] === null && $rr === '' && (int) ($claim['user_id'] ?? 0) > 0) {
            try {
                $st = Database::pdo()->prepare("SELECT COUNT(*) FROM offline_payments WHERE status IN (" . ($alsoChecked ? "'verified','checked'" : "'verified'") . ") AND user_id = ? AND amount_ngn = ? AND paid_on = ? AND id <> ?");
                $st->execute([(int) $claim['user_id'], (int) $claim['amount_ngn'], (string) ($claim['paid_on'] ?? ''), (int) ($claim['id'] ?? 0)]);
                if ((int) $st->fetchColumn() > 0) $c['reused'] = 'A payment of ₦' . number_format((int) $claim['amount_ngn']) . ' on ' . (string) ($claim['paid_on'] ?? '') . ' has already been credited to this member, and this receipt shows no reference to tell it apart.';
            } catch (Throwable $e) { error_log('[offline] same-day check: ' . $e->getMessage()); }
        }
        $tamper = array_values(array_filter((array) ($reading['tampering_signs'] ?? []), static fn($x) => trim((string) $x) !== ''));
        $c['tampering'] = $tamper ? 'Possible editing: ' . implode('; ', array_slice($tamper, 0, 3)) . '.' : null;
        $c['confidence'] = strtolower((string) ($reading['confidence'] ?? '')) === 'low' ? 'The evidence is too hard to read to be sure of it.' : null;
        $failed = array_filter($c);
        return ['passed' => !$failed, 'failed' => $failed, 'checks' => array_map(static fn($v) => $v === null ? 'ok' : $v, $c)];
    }

    /**
     * References already used. When a receipt is CHECKED: credited ones and
     * ones checked and waiting (a second photo sent alongside is the same
     * money). When it is CONFIRMED ($alsoChecked false): credited ones only —
     * two waiting twins must not each block the other for ever; the claim
     * table in credit() lets exactly one of them pay.
     */
    private static function usedRefs(int $exceptId, bool $alsoChecked = true): array
    {
        $st = Database::pdo()->prepare("SELECT receipt_ref FROM offline_payments WHERE status IN (" . ($alsoChecked ? "'verified','checked'" : "'verified'") . ") AND receipt_ref <> '' AND id <> ?");
        $st->execute([$exceptId]);
        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Read and check one payment; credit it if it passes. Safe to repeat. */
    public static function verify(int $id, string $by = 'system'): array
    {
        self::ensure();
        $p = self::get($id);
        if (!$p) return ['ok' => false, 'error' => 'No such payment.'];
        if ($p['status'] === 'verified') return ['ok' => true, 'status' => 'verified', 'payment' => $p, 'unchanged' => true];
        if ($p['status'] === 'rejected') return ['ok' => false, 'code' => 'rejected', 'error' => 'This payment was rejected. Submit it again with better evidence.'];
        $bytes = (string) @file_get_contents(av_private_path($p['evidence_file']));
        $read = $bytes === '' ? ['ok' => false, 'error' => 'The evidence file is missing.'] : self::read($bytes, (string) $p['evidence_mime']);
        $pdo = Database::pdo();
        if (!$read['ok']) {
            $pdo->prepare("UPDATE offline_payments SET status = 'held', checks = ? WHERE id = ?")->execute([json_encode(['reader' => $read['error']]), $id]);
            self::audit('offline.held', (int) $p['user_id'], '#' . $id . ' · ' . $read['error'], $by);
            return ['ok' => true, 'status' => 'held', 'reasons' => [$read['error']], 'payment' => self::get($id)];
        }
        $reading = $read['data'];
        $norm = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) ($reading['reference'] ?? '')) ?? '');
        $res = self::check($p, $reading, self::usedRefs($id));
        $pdo->prepare('UPDATE offline_payments SET reading = ?, checks = ?, receipt_ref = ? WHERE id = ?')
            ->execute([json_encode($reading, JSON_UNESCAPED_UNICODE), json_encode($res['checks'], JSON_UNESCAPED_UNICODE), mb_substr($norm, 0, 80), $id]);
        if (!$res['passed']) {
            $pdo->prepare("UPDATE offline_payments SET status = 'held' WHERE id = ?")->execute([$id]);
            self::audit('offline.held', (int) $p['user_id'], '#' . $id . ' · ' . implode(' ', $res['failed']), $by);
            return ['ok' => true, 'status' => 'held', 'reasons' => array_values($res['failed']), 'payment' => self::get($id)];
        }
        $pdo->prepare("UPDATE offline_payments SET status = 'checked' WHERE id = ? AND status <> 'verified'")->execute([$id]);
        self::audit('offline.checked', (int) $p['user_id'], '#' . $id . ' · receipt checks passed; waiting for staff to confirm the money arrived', $by);
        return ['ok' => true, 'status' => 'checked', 'payment' => self::get($id)];
    }

    /**
     * An admin confirms a CHECKED payment: they have seen the money arrive (the
     * account's statement or alert), which is the one thing a receipt image
     * cannot show. Not their own payment; not a receipt that has credited
     * money since; with a note of what they looked at, kept on the payment.
     */
    public static function confirm(int $id, string $note, string $by, string $studioRole): array
    {
        self::ensure();
        if (!in_array($studioRole, ['admin', 'superadmin'], true)) return ['ok' => false, 'code' => 'admin_only', 'error' => 'Only an admin can confirm a payment arrived.'];
        $p = self::get($id);
        if (!$p) return ['ok' => false, 'error' => 'No such payment.'];
        if ($p['status'] !== 'checked') return ['ok' => false, 'error' => 'Only a payment whose receipt has been checked is confirmed this way.'];
        $note = mb_substr(trim($note), 0, 500);
        if (mb_strlen($note) < 3) return ['ok' => false, 'code' => 'reason_required', 'error' => 'Say what you checked — e.g. "In the GTB statement, 9 Nov".'];
        if (($who = self::ownPayment($p, $by)) && !AdminRoles::alone($by, 'money', 'Confirmed an offline payment they ' . $who, 'offline#' . $id)) return ['ok' => false, 'code' => 'own_account', 'error' => 'You ' . $who . ' this payment. Another admin confirms it.'];
        if (self::grantedIt($p, $by) && !AdminRoles::alone($by, 'money', 'Confirmed a payment under an offline exception they opened', 'offline#' . $id)) return ['ok' => false, 'code' => 'granted', 'error' => 'You opened the offline exception this payment came in under. Another admin confirms the money arrived.'];
        if ($why = self::reuseNow($p)) return ['ok' => false, 'code' => 'reused', 'error' => $why];
        Database::pdo()->prepare('UPDATE offline_payments SET decision_note = ? WHERE id = ?')->execute(['CONFIRMED: ' . $note, $id]);
        self::audit('offline.confirmed', (int) $p['user_id'], '#' . $id . ' · ' . $note, $by);
        return self::credit($id, $by, 'receipt checked, money confirmed by staff: ' . $note);
    }

    /**
     * Credit a verified payment through the path that owns the money — never
     * a second implementation of it. Once only: the status flips first, and
     * both ledgers are idempotent on the reference given here.
     */
    private static function credit(int $id, string $by, string $how): array
    {
        $pdo = Database::pdo();
        /* One receipt, one credit — decided by the database, not by a read
           that a parallel request makes at the same moment. */
        $claimed = '';
        $pre = self::get($id);
        $rref = (string) ($pre['receipt_ref'] ?? '');
        if ($pre && $pre['status'] !== 'verified' && $rref !== '') {
            try {
                $pdo->prepare('INSERT INTO offline_receipt_claims (receipt_ref, payment_id, created_at) VALUES (?,?,?)')->execute([$rref, $id, self::now()]);
                $claimed = $rref;
            } catch (Throwable $e) {
                $o = $pdo->prepare('SELECT payment_id FROM offline_receipt_claims WHERE receipt_ref = ?'); $o->execute([$rref]);
                $other = (int) $o->fetchColumn();
                if ($other !== $id) {
                    $pdo->prepare("UPDATE offline_payments SET status = 'held', checks = ? WHERE id = ? AND status <> 'verified'")
                        ->execute([json_encode(['reused' => 'This receipt has already credited payment #' . $other . '.']), $id]);
                    self::audit('offline.held', (int) $pre['user_id'], '#' . $id . ' · receipt already credited #' . $other, $by);
                    return ['ok' => false, 'code' => 'reused', 'status' => 'held', 'error' => 'This receipt has already credited payment #' . $other . '. One receipt pays once.', 'payment' => self::get($id)];
                }
            }
        }
        $st = $pdo->prepare("UPDATE offline_payments SET status = 'verified', decided_by = ?, decided_at = ? WHERE id = ? AND status <> 'verified'");
        $st->execute([mb_substr($by, 0, 191), self::now(), $id]);
        if ($st->rowCount() === 0) return ['ok' => true, 'status' => 'verified', 'unchanged' => true, 'payment' => self::get($id)];
        $p = self::get($id);
        $ref = 'OFFLINE-' . $id;
        $note = 'Offline ' . $p['method'] . ' payment #' . $id . ', ' . $how;
        if ($p['purpose'] === 'dues') {
            $r = Membership::grant((int) $p['user_id'], ['months' => (int) $p['months'], 'amount_ngn' => (int) $p['amount_ngn'],
                'method' => in_array($p['method'], Membership::METHODS, true) ? $p['method'] : ($p['method'] === 'deposit' ? 'transfer' : 'other'),
                'reference' => 'P' . $id, 'note' => $note, 'actor' => $by, 'verified_offline' => $id]);
        } elseif ((string) $p['line'] !== '') {
            $r = NgvLedger::payment((int) $p['user_id'], (string) $p['line'], (int) $p['amount_ngn'],
                ['period' => (string) $p['period'], 'method' => $p['method'], 'reference' => $ref, 'note' => $note, 'receipt' => true], 0);
        } else {
            $r = NgvLedger::payOnline((int) $p['user_id'], $ref, (int) $p['amount_ngn'], ['method' => $p['method'], 'note' => $note]);
        }
        if (empty($r['ok'])) {
            /* Not credited: say so, and leave it to be looked at — never "verified" with no money moved. */
            $pdo->prepare("UPDATE offline_payments SET status = 'held', checks = ? WHERE id = ?")->execute([json_encode(['credit' => $r['error'] ?? 'not credited']), $id]);
            if ($claimed !== '') $pdo->prepare('DELETE FROM offline_receipt_claims WHERE receipt_ref = ? AND payment_id = ?')->execute([$claimed, $id]);
            return ['ok' => false, 'status' => 'held', 'error' => 'Verified, but it could not be credited: ' . ($r['error'] ?? 'unknown') . '.', 'payment' => self::get($id)];
        }
        $pdo->prepare('UPDATE offline_payments SET credited_ref = ? WHERE id = ?')->execute([$p['purpose'] === 'dues' ? (string) ($r['reference'] ?? '') : $ref, $id]);
        self::audit('offline.credited', (int) $p['user_id'], '#' . $id . ' · ₦' . number_format((int) $p['amount_ngn']) . ' · ' . $how, $by);
        if ((int) ($p['exception_id'] ?? 0) > 0) {
            /* Used: the exception closes. The next payment is through Paystack again. */
            $pdo->prepare("UPDATE offline_exceptions SET status = 'used', payment_id = ?, closed_by = ?, closed_at = ? WHERE id = ? AND status = 'open'")
                ->execute([$id, mb_substr($by, 0, 191), self::now(), (int) $p['exception_id']]);
        }
        if (class_exists('Notifications')) {
            try { Notifications::push((int) $p['user_id'], 'payment', 'Payment confirmed', 'Your ₦' . number_format((int) $p['amount_ngn']) . ' ' . $p['method'] . ' payment has been checked and credited.', '/portal/', 'offline:' . $id); }
            catch (Throwable $e) { error_log('[offline] notify: ' . $e->getMessage()); }
        }
        return ['ok' => true, 'status' => 'verified', 'payment' => self::get($id)];
    }

    /* ══ Staff decisions ════════════════════════════════════════════════════ */

    /** Reject a held payment, with a reason the payer is shown. */
    public static function reject(int $id, string $note, string $by): array
    {
        self::ensure();
        $p = self::get($id);
        if (!$p) return ['ok' => false, 'error' => 'No such payment.'];
        if ($p['status'] === 'verified') return ['ok' => false, 'code' => 'credited', 'error' => 'This payment has been credited. Reverse it on the ledger instead.'];
        $note = mb_substr(trim($note), 0, 500);
        if ($note === '') return ['ok' => false, 'code' => 'reason_required', 'error' => 'Say why — the payer is shown this.'];
        Database::pdo()->prepare("UPDATE offline_payments SET status = 'rejected', decided_by = ?, decided_at = ?, decision_note = ? WHERE id = ?")
            ->execute([mb_substr($by, 0, 191), self::now(), $note, $id]);
        self::audit('offline.rejected', (int) $p['user_id'], '#' . $id . ' · ' . $note, $by);
        return ['ok' => true, 'status' => 'rejected', 'payment' => self::get($id)];
    }

    /**
     * Approve a payment the checks did not pass. A Super Admin's, with a
     * written reason, recorded on the payment and in the audit for ever — the
     * way through when the reader is unavailable or misread a real receipt.
     *
     * Two things it is never the way through:
     *
     *   SIGNING OFF YOUR OWN. The approver may be neither the person who
     *   submitted it nor the person whose account it credits. A Super Admin
     *   who paid takes their receipt to another Super Admin, exactly as the
     *   office does on the member desk (`own_account`).
     *
     *   A RECEIPT THAT HAS ALREADY CREDITED MONEY. That check is recomputed
     *   HERE, against the record as it stands now — never read back from
     *   what was stored when the payment was first looked at. When the reader
     *   was unavailable, nothing was stored but its error, and reading
     *   `checks['reused']` from that said "ok" because the check had never
     *   run: the one case the override exists for was the one case the guard
     *   was missing. Recomputing also covers a receipt that credited money
     *   AFTER this one was held, and the same-member-same-amount-same-day
     *   copy that a receipt with no readable reference leaves behind.
     */
    public static function override(int $id, string $note, string $by, string $studioRole): array
    {
        self::ensure();
        if ($studioRole !== 'superadmin') return ['ok' => false, 'code' => 'superadmin_only', 'error' => 'Only a Super Admin can approve a payment its evidence did not verify.'];
        $p = self::get($id);
        if (!$p) return ['ok' => false, 'error' => 'No such payment.'];
        if ($p['status'] !== 'held') return ['ok' => false, 'error' => 'Only a held payment can be approved this way.'];
        $note = mb_substr(trim($note), 0, 500);
        if (mb_strlen($note) < 10) return ['ok' => false, 'code' => 'reason_required', 'error' => 'Write down why you are approving it against the check — at least a sentence.'];
        if (($who = self::ownPayment($p, $by)) && !AdminRoles::alone($by, 'money', 'Approved against the check an offline payment they ' . $who, 'offline#' . $id)) return ['ok' => false, 'code' => 'own_account', 'error' => 'You ' . $who . ' this payment. Another Super Admin approves it against the check.'];
        if (self::grantedIt($p, $by) && !AdminRoles::alone($by, 'money', 'Approved against the check a payment under an offline exception they opened', 'offline#' . $id)) return ['ok' => false, 'code' => 'granted', 'error' => 'You opened the offline exception this payment came in under. Another Super Admin approves it against the check.'];
        if ($why = self::reuseNow($p)) return ['ok' => false, 'code' => 'reused', 'error' => $why . ' That is not overridden.'];
        Database::pdo()->prepare('UPDATE offline_payments SET decision_note = ? WHERE id = ?')->execute(['OVERRIDE: ' . $note, $id]);
        self::audit('offline.override', (int) $p['user_id'], '#' . $id . ' · ' . $note, $by);
        return self::credit($id, $by, 'approved by a Super Admin against the check: ' . $note);
    }

    /**
     * Is this approver the payment's own? Either end counts: the account
     * being credited, and whoever submitted the claim. Identities here are
     * the email the actor signed in with (av_admin_actor), so they compare
     * as text; a token admin with no email compares as its role, which errs
     * towards refusing — the safe direction for a signature on money.
     */
    private static function ownPayment(array $p, string $by): string
    {
        $me = strtolower(trim($by));
        if ($me === '') return '';
        if ($me === strtolower(trim((string) ($p['submitted_by'] ?? '')))) return 'submitted';
        return self::isPayer((int) $p['user_id'], $by) ? 'are the payer on' : '';
    }

    /** Did this actor open the exception the payment came in under? */
    private static function grantedIt(array $p, string $by): bool
    {
        $me = strtolower(trim($by));
        if ($me === '' || (int) ($p['exception_id'] ?? 0) <= 0) return false;
        $ex = self::exception((int) $p['exception_id']);
        return $ex !== null && $me === strtolower(trim((string) $ex['granted_by']));
    }

    /** Is this actor the account the money would be credited to? */
    private static function isPayer(int $userId, string $by): bool
    {
        $me = strtolower(trim($by));
        if ($me === '' || $userId <= 0) return false;
        try {
            $st = Database::pdo()->prepare('SELECT email FROM lms_users WHERE id = ?');
            $st->execute([$userId]);
            return $me === strtolower(trim((string) $st->fetchColumn()));
        } catch (Throwable $e) { error_log('[offline] own-payment check: ' . $e->getMessage()); return false; }
    }

    /**
     * Has this receipt credited money — as things stand right now? The
     * reading that was stored when it was held, re-checked against today's
     * credited references. No reading at all (the reader was unavailable) is
     * not "no reuse": check() then falls back to same member, same amount,
     * same day, already credited, which is the copy a reference-less receipt
     * would otherwise slip through as.
     */
    private static function reuseNow(array $p): string
    {
        $reading = is_array($p['reading'] ?? null) ? $p['reading'] : [];
        $res = self::check($p, $reading, self::usedRefs((int) $p['id'], false), false);
        return (string) ($res['failed']['reused'] ?? '');
    }

    /* ══ Reading the record ═════════════════════════════════════════════════ */

    public static function get(int $id): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM offline_payments WHERE id = ?'); $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        $r['reading'] = json_decode((string) ($r['reading'] ?? ''), true);
        $r['checks'] = json_decode((string) ($r['checks'] ?? ''), true);
        return $r;
    }

    /** For staff: every offline payment, held first. */
    public static function queue(string $status = '', int $limit = 200): array
    {
        self::ensure();
        $w = $status !== '' ? 'WHERE o.status = ?' : '';
        $st = Database::pdo()->prepare("SELECT o.id, o.user_id, o.purpose, o.months, o.amount_ngn, o.method, o.reference, o.paid_on, o.status, o.checks, o.via, o.submitted_by, o.decided_by, o.decision_note, o.created_at, u.name, u.email
              FROM offline_payments o LEFT JOIN lms_users u ON u.id = o.user_id $w
             ORDER BY CASE o.status WHEN 'checked' THEN 0 WHEN 'held' THEN 1 WHEN 'pending' THEN 2 ELSE 3 END, o.id DESC LIMIT " . max(1, min(500, $limit)));
        $st->execute($status !== '' ? [$status] : []);
        return array_map(static fn($r) => ['checks' => json_decode((string) ($r['checks'] ?? ''), true)] + $r, $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** For the payer: their own, newest first, with what the checks said. */
    public static function forUser(int $userId): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT id, purpose, months, amount_ngn, method, reference, paid_on, status, checks, decision_note, created_at FROM offline_payments WHERE user_id = ? ORDER BY id DESC LIMIT 50');
        $st->execute([$userId]);
        return array_map(static function ($r) {
            $c = json_decode((string) ($r['checks'] ?? ''), true) ?: [];
            $r['reasons'] = array_values(array_filter($c, static fn($v) => $v !== 'ok'));
            unset($r['checks']);
            if (str_starts_with((string) $r['decision_note'], 'OVERRIDE:') || str_starts_with((string) $r['decision_note'], 'CONFIRMED:')) $r['decision_note'] = '';   // staff's note, not the payer's
            return $r;
        }, $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** The evidence file, for staff to look at. [bytes, mime] or null. */
    public static function evidence(int $id): ?array
    {
        $p = self::get($id);
        if (!$p) return null;
        $b = @file_get_contents(av_private_path((string) $p['evidence_file']));
        return $b === false ? null : [$b, (string) $p['evidence_mime']];
    }

    public static function counts(): array
    {
        self::ensure();
        return Database::pdo()->query('SELECT status, COUNT(*) FROM offline_payments GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
    }

    private static function audit(string $action, int $userId, string $detail, string $by): void
    {
        $st = Database::pdo()->prepare('SELECT email FROM lms_users WHERE id = ?'); $st->execute([$userId]);
        (new LmsRepository())->audit($action, strtolower((string) $st->fetchColumn()), $detail, $by);
    }
}
