<?php
/**
 * lib/BirthdayGifts.php — on a member's birthday, the people around them can send a wish
 * or a gift of money, and the money waits in the member's wallet until they withdraw it
 * (owner, 2026-12-20; ADR 0093).
 *
 * WHO IS ASKED
 *   Only for a member who chose to share their birthday (Milestones::PREF_BIRTHDAY, off
 *   unless they turn it on), and only to the people near them: their circle, their mentor
 *   or mentees, and members of the same centre, closest first. Nobody else learns the
 *   day. Never the birthday member themselves.
 *
 * MONEY IN
 *   A gift is at least MIN_NAIRA (₦200) and at most MAX_NAIRA, paid by the giver through
 *   the site's checkout (Payments::startCheckout). A row is written before the checkout
 *   opens, so the webhook and the return page both know whose it is (PaymentWebhook
 *   classifies it as birthday_gift ahead of everything but NGV). It counts only once the
 *   provider confirms at least the amount asked; settling is idempotent.
 *   No money gift to a member whose recorded birth year makes them under 18: wishes only.
 *
 * MONEY OUT
 *   The member asks to withdraw to a bank account, from MIN_WITHDRAW up to their balance,
 *   one request at a time. Two staff people: one approves, a different one pays it by bank
 *   transfer and records the transfer reference (one person only when they are the sole
 *   Super Admin). Nobody decides their own. Rejected or cancelled requests return to the
 *   balance. Every staff step is in the audit log.
 *
 * WISHES
 *   One wish per person per birthday, up to WISH_MAX characters, seen only by the birthday
 *   member, with the sender's first name. Every wish is checked by the AI (Groq first, the
 *   router's bulk route) before it reaches the member, and goes on its own (ADR 0109, which
 *   replaces ADR 0108's office review): a kind wish is passed on at once, an unkind one is
 *   declined and never shown. While the AI cannot answer the wish waits, and the cron asks
 *   again. The Studio lists them (Members > Birthday wishes) and can pass on or decline one
 *   only while it waits; nobody decides a wish they sent or one sent to them.
 *
 * OTHER OCCASIONS (ADR 0126)
 *   A member's other special days (lib/MemberOccasions.php) use the same wishes, the same
 *   AI check, the same people near them and the same wallet. A wish or gift carries the
 *   occasion's id in `occasion` (0 is the birthday). Each occasion is shared only when the
 *   member ticked it; gifts only for the shower occasions (MemberOccasions::KINDS).
 *
 * The zodiac is never used here: no one sees it (lib/Alignment.php).
 */
declare(strict_types=1);

final class BirthdayGifts
{
    public const MIN_NAIRA = 200;
    public const MAX_NAIRA = 50000;
    public const MIN_WITHDRAW = 200;
    public const WISH_MAX = 280;
    public const NOTE_MAX = 200;
    public const ADULT = 18;
    public const NEAR_MAX = 6;
    public const W_STATUSES = ['requested', 'approved', 'paid', 'rejected', 'cancelled'];
    /** Withdrawals that still hold money out of the balance. */
    private const HOLDING = ['requested', 'approved', 'paid'];

    private static bool $ready = false;
    /** Test hook for the AI check: fn(string $body): array{ok:bool, kind?:bool, reason?:string, error?:string}. */
    public static ?Closure $moderator = null;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        $pdo = Database::pdo();
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS birthday_wishes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            to_uid INTEGER NOT NULL DEFAULT 0,
            from_uid INTEGER NOT NULL DEFAULT 0,
            year INTEGER NOT NULL DEFAULT 0,
            body VARCHAR(300) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::execSchema($pdo, 'CREATE UNIQUE INDEX IF NOT EXISTS ux_birthday_wishes ON birthday_wishes(to_uid, from_uid, year)');
        /* Held for the office (ADR 0108). Wishes from before were already delivered: 'released'. */
        foreach (['status' => "VARCHAR(10) NOT NULL DEFAULT 'released'", 'reviewed_by' => "VARCHAR(160) NOT NULL DEFAULT ''", 'reviewed_at' => "VARCHAR(32) NOT NULL DEFAULT ''",
                  'reason' => "VARCHAR(200) NOT NULL DEFAULT ''"] as $col => $decl) {
            if (!Database::columnExists('birthday_wishes', $col)) {
                try { $pdo->exec('ALTER TABLE birthday_wishes ADD COLUMN ' . $col . ' ' . $decl); } catch (Throwable $e) { /* raced */ }
            }
        }
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS birthday_gifts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            to_uid INTEGER NOT NULL DEFAULT 0,
            from_uid INTEGER NOT NULL DEFAULT 0,
            year INTEGER NOT NULL DEFAULT 0,
            amount_kobo INTEGER NOT NULL DEFAULT 0,
            note VARCHAR(220) NOT NULL DEFAULT '',
            reference VARCHAR(64) NOT NULL DEFAULT '',
            provider VARCHAR(16) NOT NULL DEFAULT '',
            status VARCHAR(12) NOT NULL DEFAULT 'pending',
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            paid_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::execSchema($pdo, 'CREATE UNIQUE INDEX IF NOT EXISTS ux_birthday_gifts_ref ON birthday_gifts(reference)');
        Database::execSchema($pdo, 'CREATE INDEX IF NOT EXISTS ix_birthday_gifts_to ON birthday_gifts(to_uid, status)');
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS gift_withdrawals (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL DEFAULT 0,
            amount_kobo INTEGER NOT NULL DEFAULT 0,
            bank VARCHAR(80) NOT NULL DEFAULT '',
            account_no VARCHAR(10) NOT NULL DEFAULT '',
            account_name VARCHAR(120) NOT NULL DEFAULT '',
            status VARCHAR(12) NOT NULL DEFAULT 'requested',
            approved_by INTEGER NOT NULL DEFAULT 0,
            paid_by INTEGER NOT NULL DEFAULT 0,
            transfer_ref VARCHAR(80) NOT NULL DEFAULT '',
            reason VARCHAR(300) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            decided_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::execSchema($pdo, 'CREATE INDEX IF NOT EXISTS ix_gift_withdrawals_user ON gift_withdrawals(user_id, status)');
        /* Other occasions (ADR 0126): 0 is the birthday. One wish per person per occasion per year. */
        foreach (['birthday_wishes', 'birthday_gifts'] as $t) {
            if (!Database::columnExists($t, 'occasion')) {
                try { $pdo->exec('ALTER TABLE ' . $t . ' ADD COLUMN occasion INTEGER NOT NULL DEFAULT 0'); } catch (Throwable $e) { /* raced */ }
            }
        }
        Database::ensureIndex($pdo, 'ux_birthday_wishes_occ', 'birthday_wishes', 'to_uid, from_uid, year, occasion', true);
        self::dropIndex($pdo, 'ux_birthday_wishes', 'birthday_wishes');
    }

    /** Drop an index if it is there, on any driver (the old one-wish-a-year key, ADR 0126). */
    private static function dropIndex(PDO $pdo, string $name, string $table): void
    {
        try {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $st = $pdo->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? LIMIT 1');
                $st->execute([$table, $name]);
                if ($st->fetchColumn()) $pdo->exec('DROP INDEX ' . $name . ' ON ' . $table);
            } else {
                $pdo->exec('DROP INDEX IF EXISTS ' . $name);
            }
        } catch (Throwable $e) { error_log('[birthday] drop index ' . $name . ': ' . $e->getMessage()); }
    }

    /* ══ Who is celebrated, and by whom ══════════════════════════════════ */

    private static function today(): string { return class_exists('Engage') ? Engage::hqToday() : gmdate('Y-m-d'); }
    private static function now(): string { return gmdate('Y-m-d H:i:s'); }
    private static function first(string $name): string { return trim((string) strtok(trim($name), ' ')) ?: 'A member'; }

    public static function shares(int $uid): bool
    {
        return class_exists('Prefs') && class_exists('Milestones') && Prefs::get($uid, Milestones::PREF_BIRTHDAY, '') === '1';
    }

    /** Money gifts are for adults only: no gift to a member whose birth year says they are under 18. */
    public static function canReceiveMoney(int $uid, ?string $day = null): bool
    {
        $b = class_exists('Birthdays') ? Birthdays::of($uid) : null;
        if (!$b || (int) $b['year'] <= 0) return true;
        $day = $day ?? self::today();
        $age = (int) substr($day, 0, 4) - (int) $b['year'] - (substr($day, 5) < (string) $b['birthday'] ? 1 : 0);
        return $age >= self::ADULT;
    }

    /** How near $other is to $viewer: 3 circle, 3 mentor/mentee, 1 same centre, 0 not near. */
    public static function nearness(int $viewer, int $other): int
    {
        if ($viewer <= 0 || $other <= 0 || $viewer === $other) return 0;
        $db = Database::pdo();
        try {
            $st = $db->prepare("SELECT 1 FROM circle_members a JOIN circle_members b ON b.circle_id = a.circle_id
                WHERE a.user_id = ? AND b.user_id = ? AND a.status = 'active' AND b.status = 'active' LIMIT 1");
            $st->execute([$viewer, $other]);
            if ($st->fetchColumn()) return 3;
            $st = $db->prepare("SELECT 1 FROM circles c JOIN circle_members m ON m.circle_id = c.id AND m.status = 'active'
                WHERE (c.lead_id = ? AND m.user_id = ?) OR (c.lead_id = ? AND m.user_id = ?) LIMIT 1");
            $st->execute([$viewer, $other, $other, $viewer]);
            if ($st->fetchColumn()) return 3;
        } catch (Throwable $e) {}
        try {
            $st = $db->prepare("SELECT 1 FROM mentorships WHERE status = 'active' AND ((mentor_id = ? AND mentee_id = ?) OR (mentor_id = ? AND mentee_id = ?)) LIMIT 1");
            $st->execute([$viewer, $other, $other, $viewer]);
            if ($st->fetchColumn()) return 3;
        } catch (Throwable $e) {}
        try {
            $st = $db->prepare("SELECT a.centre FROM member_profiles a JOIN member_profiles b ON b.centre = a.centre WHERE a.user_id = ? AND b.user_id = ? AND a.centre <> ''");
            $st->execute([$viewer, $other]);
            if ($st->fetchColumn()) return 1;
        } catch (Throwable $e) {}
        return 0;
    }

    /**
     * The birthdays and other shared occasions today that $viewer is asked to celebrate:
     * shared, near, not their own. `occasion` is 0 for a birthday; `what` names the day.
     * @return list<array{id:int, first:string, near:int, can_give:bool, wished:bool, gave:bool, occasion:int, what:string}>
     */
    public static function celebrating(int $viewer, ?string $day = null): array
    {
        if ($viewer <= 0 || !class_exists('Birthdays')) return [];
        self::ensure();
        $day = $day ?? self::today();
        $year = (int) substr($day, 0, 4);
        $out = [];
        foreach (Birthdays::on($day) as $b) {
            $id = (int) $b['id'];
            if ($id === $viewer || !self::shares($id)) continue;
            $near = self::nearness($viewer, $id);
            if ($near === 0) continue;
            $out[] = ['id' => $id, 'first' => self::first((string) $b['name']), 'near' => $near,
                      'can_give' => self::canReceiveMoney($id, $day),
                      'wished' => self::wished($viewer, $id, $year), 'gave' => self::gave($viewer, $id, $year), 'occasion' => 0, 'what' => 'birthday'];
        }
        if (class_exists('MemberOccasions')) {
            foreach (MemberOccasions::on($day) as $o) {
                $id = $o['user_id'];
                if ($id === $viewer) continue;
                $near = self::nearness($viewer, $id);
                if ($near === 0) continue;
                $out[] = ['id' => $id, 'first' => self::first((string) $o['name']), 'near' => $near,
                          'can_give' => $o['shower'] && self::canReceiveMoney($id, $day),
                          'wished' => self::wished($viewer, $id, $year, $o['id']), 'gave' => self::gave($viewer, $id, $year, $o['id']),
                          'occasion' => $o['id'], 'what' => MemberOccasions::what($o)];
            }
        }
        usort($out, static fn($a, $b) => [$b['near'], $a['first']] <=> [$a['near'], $b['first']]);
        return array_slice($out, 0, self::NEAR_MAX);
    }

    /** Is $to celebrated by $from today, for their birthday (0) or occasion $occ? The one check every write makes. */
    private static function mayCelebrate(int $from, int $to, string $day, int $occ = 0): bool
    {
        if ($from <= 0 || $to <= 0 || $from === $to) return false;
        if ($occ > 0) {
            if (!class_exists('MemberOccasions') || !MemberOccasions::isOn($occ, $to, $day)) return false;
        } elseif (!class_exists('Birthdays') || !Birthdays::isOn($to, $day) || !self::shares($to)) return false;
        return self::nearness($from, $to) > 0;
    }

    private static function wished(int $from, int $to, int $year, int $occ = 0): bool
    {
        $st = Database::pdo()->prepare('SELECT 1 FROM birthday_wishes WHERE from_uid = ? AND to_uid = ? AND year = ? AND occasion = ?');
        $st->execute([$from, $to, $year, $occ]);
        return (bool) $st->fetchColumn();
    }

    private static function gave(int $from, int $to, int $year, int $occ = 0): bool
    {
        $st = Database::pdo()->prepare("SELECT 1 FROM birthday_gifts WHERE from_uid = ? AND to_uid = ? AND year = ? AND occasion = ? AND status = 'paid'");
        $st->execute([$from, $to, $year, $occ]);
        return (bool) $st->fetchColumn();
    }

    /** The words for a wish's or gift's day: "birthday", or the occasion as the member named it. */
    private static function whatOf(int $occ): string
    {
        if ($occ <= 0 || !class_exists('MemberOccasions')) return 'birthday';
        $o = MemberOccasions::get($occ);
        return $o ? MemberOccasions::what($o) : 'special day';
    }

    /* ══ Wishes ══════════════════════════════════════════════════════════ */

    public static function wish(int $from, int $to, string $body, ?string $day = null, int $occ = 0): array
    {
        self::ensure();
        $day = $day ?? self::today();
        $body = trim((string) preg_replace('/\s+/u', ' ', $body));
        if ($body === '') return self::no('Write a few words first.');
        if (mb_strlen($body) > self::WISH_MAX) return self::no('Keep it to ' . self::WISH_MAX . ' characters.');
        if (!self::mayCelebrate($from, $to, $day, $occ)) return self::no($occ > 0 ? 'You can send a wish only on the day of someone near you who shares it.' : 'You can send a wish only on the birthday of someone near you who shares it.');
        $year = (int) substr($day, 0, 4);
        if (self::wished($from, $to, $year, $occ)) return self::no('You have already sent a wish this year.');
        try {
            Database::pdo()->prepare("INSERT INTO birthday_wishes (to_uid, from_uid, year, body, created_at, status, occasion) VALUES (?,?,?,?,?,'held',?)")->execute([$to, $from, $year, $body, self::now(), $occ]);
        } catch (Throwable $e) { return self::no('You have already sent a wish this year.'); }
        $id = (int) Database::pdo()->lastInsertId();
        /* The AI checks it now; passed on or declined at once, or it waits for the cron to ask again. */
        $m = self::moderate($id);
        return ['ok' => true, 'status' => $m, 'held' => $m === 'held'];
    }

    /**
     * The AI's check of one waiting wish (ADR 0109). Returns the wish's status after it:
     * 'released' (kind: the member gets it and a bell), 'declined' (never shown), or 'held'
     * (the AI could not answer: the cron asks again). A link, an email address or a phone
     * number is declined without asking: a wish is words, not contact details.
     */
    public static function moderate(int $id): string
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM birthday_wishes WHERE id = ? AND status = 'held'");
        $st->execute([$id]);
        $w = $st->fetch(PDO::FETCH_ASSOC);
        if (!$w) return 'none';
        $body = (string) $w['body'];
        if (preg_match('~https?://|www\.|\.(com|ng|net|org)\b|@|\d[\d\s-]{8,}\d~i', $body)) return self::settleWish($w, false, 'Wishes cannot carry links, emails or phone numbers.', 'rules');
        $r = self::$moderator ? (self::$moderator)($body) : self::askAi($body);
        if (empty($r['ok'])) return 'held';
        return self::settleWish($w, !empty($r['kind']), mb_substr((string) ($r['reason'] ?? ''), 0, 200), 'ai:' . (string) ($r['via'] ?? 'groq'));
    }

    /** Ask the AI, Groq first (the bulk route). @return array{ok:bool, kind?:bool, reason?:string, via?:string, error?:string} */
    private static function askAi(string $body): array
    {
        if (!class_exists('AvRouter') || !AvRouter::available(AvRouter::JOB_BULK)) return ['ok' => false, 'error' => 'No AI is available.'];
        $sys = 'You check birthday and anniversary wishes that members of Afrovanguard, a Nigerian youth organisation, send each other. '
             . 'A wish is fine if it is kind, friendly or neutral, in any language or Pidgin, even if short or informal. '
             . 'It is NOT fine if it insults, mocks, harasses, threatens, is sexual, hateful, a scam, asks for money, or advertises. '
             . 'Answer in JSON only: {"kind":true|false,"reason":"a few plain words"}';
        $r = AvRouter::complete(AvRouter::JOB_BULK, 'Wish: ' . $body, ['system' => $sys, 'max_tokens' => 80, 'temperature' => 0.0, 'actor' => 'birthday.wish']);
        if (empty($r['ok'])) return ['ok' => false, 'error' => (string) ($r['error'] ?? '')];
        $j = json_decode((string) preg_replace('/^[^{]*|[^}]*$/s', '', (string) $r['text']), true);
        if (!is_array($j) || !array_key_exists('kind', $j)) return ['ok' => false, 'error' => 'The AI answered, but not in the expected form.'];
        return ['ok' => true, 'kind' => $j['kind'] === true, 'reason' => (string) ($j['reason'] ?? ''), 'via' => (string) ($r['provider'] ?? '')];
    }

    /** Pass a waiting wish on or decline it, once; audited. */
    private static function settleWish(array $w, bool $release, string $reason, string $by): string
    {
        $id = (int) $w['id'];
        $up = Database::pdo()->prepare("UPDATE birthday_wishes SET status = ?, reviewed_by = ?, reviewed_at = ?, reason = ? WHERE id = ? AND status = 'held'");
        $up->execute([$release ? 'released' : 'declined', mb_substr($by, 0, 160), self::now(), $reason, $id]);
        if ($up->rowCount() !== 1) return 'none';
        $occ = (int) ($w['occasion'] ?? 0);
        if ($release) self::bell((int) $w['to_uid'], 'bday-wish:' . (int) $w['year'] . ':' . (int) $w['from_uid'] . ($occ > 0 ? ':o' . $occ : ''),
            self::nameOf((int) $w['from_uid']) . ($occ > 0 ? ' sent you a wish for your ' . self::whatOf($occ) : ' sent you a birthday wish'), (string) $w['body']);
        if (class_exists('AdminAudit')) AdminAudit::log('people', $release ? 'birthday_wish_released' : 'birthday_wish_declined', 'birthday_wish:' . $id,
            ($release ? 'Passed on' : 'Declined') . ' a birthday wish from user ' . (int) $w['from_uid'] . ' to user ' . (int) $w['to_uid'] . ($reason !== '' ? ': ' . $reason : ''), null, $by);
        return $release ? 'released' : 'declined';
    }

    /** The cron: ask the AI again about wishes still waiting (up to $max). Returns how many were decided. */
    public static function moderateHeld(int $max = 20): int
    {
        self::ensure();
        $ids = Database::pdo()->query("SELECT id FROM birthday_wishes WHERE status = 'held' ORDER BY id LIMIT " . max(1, min(100, $max)))->fetchAll(PDO::FETCH_COLUMN);
        $n = 0;
        foreach ($ids as $id) if (in_array(self::moderate((int) $id), ['released', 'declined'], true)) $n++;
        return $n;
    }

    /** Wishes for the office: 'held' (waiting), 'released', 'declined' or 'all', newest first. */
    public static function wishQueue(string $status = 'held'): array
    {
        self::ensure();
        $where = in_array($status, ['held', 'released', 'declined'], true) ? 'WHERE w.status = ' . Database::pdo()->quote($status) : '';
        $rows = Database::pdo()->query("SELECT w.*, f.name AS from_name, f.email AS from_email, t.name AS to_name, t.email AS to_email FROM birthday_wishes w
            LEFT JOIN lms_users f ON f.id = w.from_uid LEFT JOIN lms_users t ON t.id = w.to_uid $where ORDER BY w.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map(static fn($r) => ['id' => (int) $r['id'], 'from' => (string) $r['from_name'], 'to' => (string) $r['to_name'], 'body' => (string) $r['body'],
            'status' => (string) $r['status'], 'at' => (string) $r['created_at'], 'reviewed_by' => (string) $r['reviewed_by'], 'reason' => (string) ($r['reason'] ?? ''),
            'from_email' => strtolower((string) $r['from_email']), 'to_email' => strtolower((string) $r['to_email'])], $rows);
    }

    /**
     * While the AI cannot answer, the office may pass a waiting wish on or decline it. $actor is the
     * Studio account's email: nobody decides a wish they sent or one sent to them. Audited.
     */
    public static function decideWish(int $id, bool $release, string $actor): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT w.*, f.email AS from_email, t.email AS to_email FROM birthday_wishes w LEFT JOIN lms_users f ON f.id = w.from_uid LEFT JOIN lms_users t ON t.id = w.to_uid WHERE w.id = ?');
        $st->execute([$id]);
        $w = $st->fetch(PDO::FETCH_ASSOC);
        if (!$w) return self::no('No such wish.', 'not_found');
        $me = strtolower(trim($actor));
        if ($me === '' || (in_array($me, [strtolower((string) $w['from_email']), strtolower((string) $w['to_email'])], true)
                           && !AdminRoles::alone($me, 'gifts', ($release ? 'Released' : 'Held back') . ' a birthday wish they sent or received', 'wish:' . $id))) return self::no('Somebody else decides a wish you sent or one sent to you.', 'own');
        if (self::settleWish($w, $release, 'Decided by the office while the AI could not answer.', $actor) === 'none') return self::no('That wish has already been decided.', 'state');
        return ['ok' => true];
    }

    /** The member's own wishes for a year and occasion (0, the birthday): only those passed on. Nobody else reads them. */
    public static function wishesFor(int $uid, ?int $year = null, int $occ = 0): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT w.body, w.created_at, u.name FROM birthday_wishes w LEFT JOIN lms_users u ON u.id = w.from_uid WHERE w.to_uid = ? AND w.year = ? AND w.occasion = ? AND w.status = 'released' ORDER BY w.id");
        $st->execute([$uid, $year ?? (int) substr(self::today(), 0, 4), $occ]);
        return array_map(fn($r) => ['from' => self::first((string) $r['name']), 'body' => (string) $r['body'], 'at' => (string) $r['created_at']], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /* ══ Money in ════════════════════════════════════════════════════════ */

    /** Check a gift and write its row; the caller opens the checkout with what comes back. */
    public static function prepare(int $from, int $to, $naira, string $note = '', ?string $day = null, int $occ = 0): array
    {
        self::ensure();
        $day = $day ?? self::today();
        if (!is_numeric($naira) || (float) $naira != (int) $naira) return self::no('Give a whole number of naira.');
        $n = (int) $naira;
        if ($n < self::MIN_NAIRA) return self::no('The smallest gift is ₦' . self::MIN_NAIRA . '.');
        if ($n > self::MAX_NAIRA) return self::no('The largest gift here is ₦' . number_format(self::MAX_NAIRA) . '.');
        if (!self::mayCelebrate($from, $to, $day, $occ)) return self::no($occ > 0 ? 'You can give only on the day of someone near you who shares it.' : 'You can give only on the birthday of someone near you who shares it.');
        if ($occ > 0 && !(MemberOccasions::get($occ)['shower'] ?? false)) return self::no('This occasion is celebrated with wishes. Send one instead.');
        if (!self::canReceiveMoney($to, $day)) return self::no('Money gifts are for adult members. Send a wish instead.');
        $note = trim((string) preg_replace('/\s+/u', ' ', $note));
        if (mb_strlen($note) > self::NOTE_MAX) return self::no('Keep the note to ' . self::NOTE_MAX . ' characters.');
        $ref = Payments::reference('bday');
        Database::pdo()->prepare('INSERT INTO birthday_gifts (to_uid, from_uid, year, amount_kobo, note, reference, provider, status, created_at, occasion) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$to, $from, (int) substr($day, 0, 4), $n * 100, $note, $ref, Payments::route(), 'pending', self::now(), $occ]);
        return ['ok' => true, 'id' => (int) Database::pdo()->lastInsertId(), 'reference' => $ref, 'amount_kobo' => $n * 100, 'first' => self::nameOf($to), 'what' => self::whatOf($occ)];
    }

    /** Is this reference a birthday gift? PaymentWebhook asks. */
    public static function owns(string $ref): bool
    {
        if ($ref === '') return false;
        try { self::ensure(); $st = Database::pdo()->prepare('SELECT 1 FROM birthday_gifts WHERE reference = ?'); $st->execute([$ref]); return (bool) $st->fetchColumn(); }
        catch (Throwable $e) { return false; }
    }

    /**
     * Count a confirmed payment. Idempotent: only a pending row turns paid, once, and only
     * when the provider confirms at least the amount asked.
     */
    public static function settle(string $ref, bool $paid, int $amountMinor): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM birthday_gifts WHERE reference = ?');
        $st->execute([$ref]);
        $g = $st->fetch(PDO::FETCH_ASSOC);
        if (!$g) return self::no('No such gift.', 'not_found');
        if ($g['status'] === 'paid') return ['ok' => true, 'already' => true, 'gift' => self::shapeGift($g)];
        if (!$paid) return self::no('The payment has not gone through.', 'unpaid');
        if ($amountMinor < (int) $g['amount_kobo']) return self::no('The amount paid does not match the gift.', 'amount');
        $up = Database::pdo()->prepare("UPDATE birthday_gifts SET status = 'paid', paid_at = ? WHERE id = ? AND status = 'pending'");
        $up->execute([self::now(), (int) $g['id']]);
        if ($up->rowCount() === 1) {
            $occ = (int) ($g['occasion'] ?? 0);
            self::bell((int) $g['to_uid'], 'bday-gift:' . $g['id'], self::nameOf((int) $g['from_uid']) . ($occ > 0 ? ' sent you a gift for your ' . self::whatOf($occ) . ' of ' : ' sent you a birthday gift of ') . self::naira((int) $g['amount_kobo']),
                ($g['note'] !== '' ? $g['note'] . ' ' : '') . 'It is in your wallet.', '/portal/#wallet');
        }
        $g['status'] = 'paid';
        return ['ok' => true, 'gift' => self::shapeGift($g)];
    }

    /** The return page: verify with the provider the row was opened on, then settle. Only the giver may ask. */
    public static function confirm(int $from, string $ref): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM birthday_gifts WHERE reference = ? AND from_uid = ?');
        $st->execute([$ref, $from]);
        $g = $st->fetch(PDO::FETCH_ASSOC);
        if (!$g) return self::no('No such gift.', 'not_found');
        if ($g['status'] === 'paid') return ['ok' => true, 'gift' => self::shapeGift($g)];
        $v = Payments::verifyBy((string) $g['provider'], $ref);
        return self::settle($ref, !empty($v['paid']), (int) ($v['amount_minor'] ?? 0));
    }

    /** Gifts received, newest first, with the giver's first name. */
    public static function received(int $uid, int $limit = 30): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT g.*, u.name AS from_name FROM birthday_gifts g LEFT JOIN lms_users u ON u.id = g.from_uid WHERE g.to_uid = ? AND g.status = 'paid' ORDER BY g.paid_at DESC, g.id DESC LIMIT " . max(1, min(200, $limit)));
        $st->execute([$uid]);
        return array_map([self::class, 'shapeGift'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    private static function shapeGift(array $g): array
    {
        return ['id' => (int) $g['id'], 'amount_kobo' => (int) $g['amount_kobo'], 'note' => (string) $g['note'], 'status' => (string) $g['status'],
                'from' => self::first((string) ($g['from_name'] ?? self::nameOf((int) $g['from_uid']))), 'to' => self::nameOf((int) $g['to_uid']), 'at' => (string) ($g['paid_at'] ?: $g['created_at'])];
    }

    /* ══ The wallet ══════════════════════════════════════════════════════ */

    /** Gifts paid in, less withdrawals that still hold money (asked, approved or paid). */
    public static function balance(int $uid): int
    {
        self::ensure();
        $db = Database::pdo();
        $st = $db->prepare("SELECT COALESCE(SUM(amount_kobo), 0) FROM birthday_gifts WHERE to_uid = ? AND status = 'paid'");
        $st->execute([$uid]);
        $in = (int) $st->fetchColumn();
        $st = $db->prepare("SELECT COALESCE(SUM(amount_kobo), 0) FROM gift_withdrawals WHERE user_id = ? AND status IN ('requested','approved','paid')");
        $st->execute([$uid]);
        return $in - (int) $st->fetchColumn();
    }

    public static function withdrawals(int $uid): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM gift_withdrawals WHERE user_id = ? ORDER BY id DESC LIMIT 20');
        $st->execute([$uid]);
        return array_map([self::class, 'shapeW'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    public static function requestWithdrawal(int $uid, $naira, string $bank, string $accountNo, string $accountName): array
    {
        self::ensure();
        if (!is_numeric($naira) || (float) $naira != (int) $naira) return self::no('Give a whole number of naira.');
        $n = (int) $naira;
        $bank = trim($bank); $accountName = trim($accountName); $accountNo = preg_replace('/\D/', '', $accountNo);
        if ($n < self::MIN_WITHDRAW) return self::no('The smallest withdrawal is ₦' . self::MIN_WITHDRAW . '.');
        if ($bank === '' || mb_strlen($bank) > 80) return self::no('Name your bank.');
        if (strlen($accountNo) !== 10) return self::no('An account number has 10 digits.');
        if ($accountName === '' || mb_strlen($accountName) > 120) return self::no('Give the name on the account.');
        $db = Database::pdo();
        $db->beginTransaction();
        try {
            $st = $db->prepare("SELECT COUNT(*) FROM gift_withdrawals WHERE user_id = ? AND status IN ('requested','approved')");
            $st->execute([$uid]);
            if ((int) $st->fetchColumn() > 0) { $db->rollBack(); return self::no('You already have a withdrawal waiting. It will be paid soon.'); }
            if ($n * 100 > self::balance($uid)) { $db->rollBack(); return self::no('That is more than your gift balance.'); }
            $db->prepare('INSERT INTO gift_withdrawals (user_id, amount_kobo, bank, account_no, account_name, status, created_at) VALUES (?,?,?,?,?,?,?)')
               ->execute([$uid, $n * 100, $bank, $accountNo, $accountName, 'requested', self::now()]);
            $id = (int) $db->lastInsertId();
            $db->commit();
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
        return ['ok' => true, 'id' => $id, 'balance_kobo' => self::balance($uid)];
    }

    public static function cancelWithdrawal(int $uid, int $id): array
    {
        self::ensure();
        $up = Database::pdo()->prepare("UPDATE gift_withdrawals SET status = 'cancelled', decided_at = ? WHERE id = ? AND user_id = ? AND status = 'requested'");
        $up->execute([self::now(), $id, $uid]);
        return $up->rowCount() === 1 ? ['ok' => true, 'balance_kobo' => self::balance($uid)] : self::no('Only a request not yet approved can be cancelled.');
    }

    /* ══ Staff: paying out ═══════════════════════════════════════════════ */

    /** Withdrawals for the Studio, oldest waiting first. Bank details are shown only here. */
    public static function queue(string $status = 'open'): array
    {
        self::ensure();
        $where = $status === 'open' ? "w.status IN ('requested','approved')" : (in_array($status, self::W_STATUSES, true) ? 'w.status = ' . Database::pdo()->quote($status) : '1=1');
        $rows = Database::pdo()->query("SELECT w.*, u.name, u.email FROM gift_withdrawals w LEFT JOIN lms_users u ON u.id = w.user_id WHERE $where ORDER BY w.id LIMIT 200")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map(fn($r) => self::shapeW($r) + ['member' => (string) $r['name'], 'email' => (string) $r['email'], 'user_id' => (int) $r['user_id'],
                                                        'bank' => (string) $r['bank'], 'account_no' => (string) $r['account_no'], 'account_name' => (string) $r['account_name'],
                                                        'approved_by' => (int) $r['approved_by'], 'paid_by' => (int) $r['paid_by']], $rows);
    }

    public static function approve(int $id, int $staffUid, string $actor): array
    {
        $w = self::row($id);
        if (!$w) return self::no('No such withdrawal.', 'not_found');
        if ((int) $w['user_id'] === $staffUid && !AdminRoles::alone($staffUid, 'gifts', 'Approved their own gift withdrawal', 'gift_withdrawal:' . $id)) return self::no('You cannot decide your own withdrawal.', 'own');
        $up = Database::pdo()->prepare("UPDATE gift_withdrawals SET status = 'approved', approved_by = ?, decided_at = ? WHERE id = ? AND status = 'requested'");
        $up->execute([$staffUid, self::now(), $id]);
        if ($up->rowCount() !== 1) return self::no('Only a new request can be approved.', 'state');
        self::audit('gift_withdrawal_approved', $w, $actor);
        return ['ok' => true];
    }

    public static function reject(int $id, int $staffUid, string $actor, string $reason): array
    {
        $w = self::row($id);
        if (!$w) return self::no('No such withdrawal.', 'not_found');
        if ((int) $w['user_id'] === $staffUid && !AdminRoles::alone($staffUid, 'gifts', 'Rejected their own gift withdrawal', 'gift_withdrawal:' . $id)) return self::no('You cannot decide your own withdrawal.', 'own');
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 300) return self::no('Say why, in a line, so the member knows what to fix.');
        $up = Database::pdo()->prepare("UPDATE gift_withdrawals SET status = 'rejected', reason = ?, decided_at = ? WHERE id = ? AND status IN ('requested','approved')");
        $up->execute([$reason, self::now(), $id]);
        if ($up->rowCount() !== 1) return self::no('Only a request not yet paid can be rejected.', 'state');
        self::audit('gift_withdrawal_rejected', $w, $actor, $reason);
        self::bell((int) $w['user_id'], 'gift-w:' . $id . ':rejected', 'Your withdrawal was not paid', $reason . ' The money is back in your wallet.', '/portal/#wallet');
        return ['ok' => true];
    }

    /** Record the bank transfer. A different person from the approver, unless they are the only Super Admin. */
    public static function markPaid(int $id, int $staffUid, string $actor, string $transferRef): array
    {
        $w = self::row($id);
        if (!$w) return self::no('No such withdrawal.', 'not_found');
        if ((int) $w['user_id'] === $staffUid && !AdminRoles::alone($staffUid, 'gifts', 'Recorded the payment of their own gift withdrawal', 'gift_withdrawal:' . $id)) return self::no('You cannot decide your own withdrawal.', 'own');
        if ($w['status'] !== 'approved') return self::no('Approve it first.', 'state');
        $alone = (int) $w['approved_by'] === $staffUid && AdminRoles::alone($staffUid, 'gifts', 'Recorded the payment of a withdrawal they approved', 'gift_withdrawal:' . $id);
        if ((int) $w['approved_by'] === $staffUid && !$alone) return self::no('Someone other than the approver records the payment.', 'same_person');
        $transferRef = trim($transferRef);
        if ($transferRef === '' || mb_strlen($transferRef) > 80) return self::no('Give the bank transfer reference.');
        $up = Database::pdo()->prepare("UPDATE gift_withdrawals SET status = 'paid', paid_by = ?, transfer_ref = ?, decided_at = ? WHERE id = ? AND status = 'approved'");
        $up->execute([$staffUid, $transferRef, self::now(), $id]);
        if ($up->rowCount() !== 1) return self::no('It was already decided.', 'state');
        self::audit('gift_withdrawal_paid', $w, $actor, ($alone && (int) $w['approved_by'] === $staffUid ? '[alone: only Super Admin] ' : '') . 'transfer ' . $transferRef);
        self::bell((int) $w['user_id'], 'gift-w:' . $id . ':paid', 'Your withdrawal of ' . self::naira((int) $w['amount_kobo']) . ' was paid', 'Sent to your ' . $w['bank'] . ' account.', '/portal/#wallet');
        return ['ok' => true];
    }

    private static function row(int $id): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM gift_withdrawals WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function shapeW(array $r): array
    {
        return ['id' => (int) $r['id'], 'amount_kobo' => (int) $r['amount_kobo'], 'status' => (string) $r['status'], 'reason' => (string) $r['reason'],
                'bank' => (string) $r['bank'], 'account_last4' => substr((string) $r['account_no'], -4), 'transfer_ref' => (string) $r['transfer_ref'],
                'at' => (string) $r['created_at'], 'decided_at' => (string) $r['decided_at']];
    }

    private static function audit(string $action, array $w, string $actor, string $more = ''): void
    {
        if (!class_exists('AdminAudit')) return;
        try { AdminAudit::log('wallet', $action, 'gift_withdrawal:' . $w['id'], 'Member ' . $w['user_id'] . ', ' . self::naira((int) $w['amount_kobo']) . ($more !== '' ? ', ' . $more : ''), null, $actor); } catch (Throwable $e) {}
    }

    /* ══ The birthday card ═══════════════════════════════════════════════ */

    public const CARD_SIZE = 1080;

    /** A 1080px card for the member's own birthday: their first name and the family's wish. No sign, no age. The holiday card (HolidayGift) is the same card with its own headline and line. */
    public static function cardPng(string $first, int $year, ?string $photo = null, ?string $message = null, string $headline = 'HAPPY BIRTHDAY'): ?string
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagettftext')) return null;
        $fd = AV_ROOT . '/assets/site/fonts/';
        $serif = $fd . 'CormorantGaramond-600.ttf';
        $serifB = $fd . 'CormorantGaramond-700.ttf';
        $sans = $fd . 'SourceSans3-500.ttf';
        foreach ([$serif, $serifB, $sans] as $f) if (!is_file($f)) return null;
        $first = mb_substr(trim($first) !== '' ? trim($first) : 'Friend', 0, 24);
        $face = ($photo !== null && $photo !== '') ? @imagecreatefromstring($photo) : false;

        // Drawn at twice the size, then scaled down, so the shapes come out smooth.
        $S = 2; $W = self::CARD_SIZE * $S;
        $im = imagecreatetruecolor($W, $W);
        if (!$im) return null;
        imagealphablending($im, true);
        $rgb = static fn (int $hex, int $a = 0) => imagecolorallocatealpha($im, ($hex >> 16) & 255, ($hex >> 8) & 255, $hex & 255, $a);
        $night = $rgb(0x111014); $gold = $rgb(0xF3B416); $deep = $rgb(0xC98A0B);
        $cream = $rgb(0xF5EDDA); $soft = $rgb(0xF5EDDA, 18);

        imagefilledrectangle($im, 0, 0, $W, $W, $night);
        // A soft warm glow behind the name, drawn small and scaled up so it stays smooth.
        $g = 160; $glow = imagecreatetruecolor($g, $g);
        for ($py = 0; $py < $g; $py++) for ($px = 0; $px < $g; $px++) {
            $d = min(1.0, hypot(($px - $g / 2) / ($g * 0.46), ($py - $g * 0.52) / ($g * 0.38)));
            $t = 1 - $d * $d * (3 - 2 * $d);   // smoothstep fade
            imagesetpixel($glow, $px, $py, imagecolorallocate($glow, (int) (0x11 + (0x4A - 0x11) * $t), (int) (0x10 + (0x2C - 0x10) * $t), (int) (0x14 + (0x10 - 0x14) * $t)));
        }
        imagecopyresampled($im, $glow, 0, 0, 0, 0, $W, $W, $g, $g);
        imagedestroy($glow);

        // Confetti around the edges, the same every time for the same name and year.
        $seed = crc32($first . $year);
        $rand = static function (int $lo, int $hi) use (&$seed): int { $seed = ($seed * 1103515245 + 12345) & 0x7FFFFFFF; return $lo + $seed % max(1, $hi - $lo + 1); };
        $colours = [$gold, $gold, $deep, $cream, $rgb(0xE07A5F), $rgb(0x2A9D8F)];
        for ($i = 0, $placed = 0; $i < 400 && $placed < 90; $i++) {
            $x = $rand(60, 1020) * $S; $y = $rand(60, 1020) * $S;
            $cx = abs($x / $S - 540); $cy = $y / $S;
            $textTop = $face ? 440 : 330;
            if (($cx < 480 && $cy > $textTop && $cy < $textTop + 510) || ($cx < 220 && $cy > 840 && $cy < 1010)) continue;   // keep the words clear
            if ($face ? hypot($cx, $cy - 250) < 215 : ($cx < 110 && $cy > 100 && $cy < 300)) continue;                // and the photo or seal
            $placed++;
            $c = $colours[$rand(0, count($colours) - 1)];
            $kind = $rand(0, 2); $len = $rand(10, 26) * $S; $wid = $rand(4, 8) * $S;
            if ($kind === 0) { imagefilledellipse($im, $x, $y, $wid * 2, $wid * 2, $c); continue; }
            $a = $rand(0, 359) * M_PI / 180; $dx = cos($a); $dy = sin($a);
            if ($kind === 2) $wid = (int) ($wid / 2) + $S;   // thin streamer
            $pts = [];
            foreach ([[-1, -1], [1, -1], [1, 1], [-1, 1]] as [$u, $v]) {
                $pts[] = (int) ($x + $u * $len / 2 * $dx - $v * $wid / 2 * $dy);
                $pts[] = (int) ($y + $u * $len / 2 * $dy + $v * $wid / 2 * $dx);
            }
            imagefilledpolygon($im, $pts, $c);
        }

        // Thin gold frame.
        imagesetthickness($im, 2 * $S);
        imagerectangle($im, 36 * $S, 36 * $S, $W - 36 * $S, $W - 36 * $S, $rgb(0xF3B416, 60));
        imagesetthickness($im, 1);

        $center = static function (string $t, string $font, float $size, int $y, $col, int $track = 0) use ($im, $W): void {
            if ($track > 0) {   // letter-spaced capitals
                $chars = mb_str_split($t); $w = 0; $ws = [];
                foreach ($chars as $ch) { $b = imagettfbbox($size, 0, $font, $ch); $ws[] = $b[2] - $b[0]; $w += end($ws) + $track; }
                $x = ($W - ($w - $track)) / 2;
                foreach ($chars as $k => $ch) { imagettftext($im, $size, 0, (int) $x, $y, $col, $font, $ch); $x += $ws[$k] + $track; }
                return;
            }
            $b = imagettfbbox($size, 0, $font, $t);
            imagettftext($im, $size, 0, (int) (($W - ($b[2] - $b[0])) / 2), $y, $col, $font, $t);
        };

        // Their photo in a gold ring, with the seal pinned to it; or the seal alone.
        $sealFile = AV_ROOT . '/assets/site/av-seal-256.png';
        $seal = is_file($sealFile) ? @imagecreatefrompng($sealFile) : false;
        $top = 300; $nameMax = 150;
        if ($face) {
            $cx = (int) ($W / 2); $cy = 250 * $S; $rad = 160 * $S;
            imagefilledellipse($im, $cx, $cy, 2 * $rad + 16 * $S, 2 * $rad + 16 * $S, $gold);
            // A square from the head-and-shoulders photo: full height, centred across.
            $fw = imagesx($face); $fh = imagesy($face); $side = min($fw, $fh);
            $sq = imagecreatetruecolor(2 * $rad, 2 * $rad);
            imagecopyresampled($sq, $face, 0, 0, (int) (($fw - $side) / 2), 0, 2 * $rad, 2 * $rad, $side, $side);
            $r2 = $rad * $rad;
            for ($py = 0; $py < 2 * $rad; $py++) {
                $dy = $py - $rad + 0.5; $half = (int) floor(sqrt(max(0, $r2 - $dy * $dy)));
                for ($px = $rad - $half; $px < $rad + $half; $px++) imagesetpixel($im, $cx - $rad + $px, $cy - $rad + $py, imagecolorat($sq, $px, $py));
            }
            imagedestroy($sq); imagedestroy($face);
            if ($seal) {
                $d = 100 * $S; $sx = (int) ($cx + $rad * 0.78); $sy = (int) ($cy + $rad * 0.72);
                imagecopyresampled($im, $seal, $sx - (int) ($d / 2), $sy - (int) ($d / 2), 0, 0, $d, $d, imagesx($seal), imagesy($seal));
            }
            $top = 430; $nameMax = 128;
        } elseif ($seal) {
            $d = 150 * $S;
            imagecopyresampled($im, $seal, (int) (($W - $d) / 2), 120 * $S, 0, 0, $d, $d, imagesx($seal), imagesy($seal));
            $top = 340;
        }
        if ($seal) imagedestroy($seal);

        $center(mb_strtoupper($headline), $sans, 26 * $S, ($top + 60) * $S, $gold, 10 * $S);
        $pad = 110 * $S; $size = $nameMax * $S;
        for (; $size >= 64 * $S; $size -= 6 * $S) { $b = imagettfbbox($size, 0, $serifB, $first); if ($b[2] - $b[0] <= $W - 2 * $pad) break; }
        $nameY = ($top + 90) * $S + $size;
        $center($first, $serifB, $size, $nameY, $cream);
        $y = $nameY + 70 * $S;
        imagefilledrectangle($im, (int) ($W / 2 - 40 * $S), $y, (int) ($W / 2 + 40 * $S), $y + 3 * $S, $gold);
        $y += 80 * $S;
        $message = trim((string) ($message ?? '')) !== '' ? trim((string) $message) : 'Here is to a year of growth, courage and good friends.';
        $ms = 40 * $S; $lines = AffirmationCard::wrap($message, $serif, $ms, $W - 2 * $pad);
        if (count($lines) > 3) { $ms = 34 * $S; $lines = array_slice(AffirmationCard::wrap($message, $serif, $ms, $W - 2 * $pad), 0, 4); }
        foreach ($lines as $ln) { $center($ln, $serif, $ms, $y, $soft); $y += (int) ($ms * 1.4); }
        $center('AFROVANGUARD  ·  ' . $year, $sans, 18 * $S, $W - 80 * $S, $rgb(0xF3B416, 30), 6 * $S);

        $out = imagecreatetruecolor(self::CARD_SIZE, self::CARD_SIZE);
        imagecopyresampled($out, $im, 0, 0, 0, 0, self::CARD_SIZE, self::CARD_SIZE, $W, $W);
        imagedestroy($im);
        ob_start(); imagepng($out, null, 6); $bytes = (string) ob_get_clean();
        imagedestroy($out);
        return $bytes !== '' ? $bytes : null;
    }

    /**
     * The address of the member's photo: their member card photo, else the photo on
     * their team profile (same email), else ''. Only addresses photoSource() accepts.
     */
    public static function photoUrl(int $uid): string
    {
        $url = class_exists('CardPhoto') ? trim((string) (CardPhoto::of($uid)['photo'] ?? '')) : '';
        if ($url !== '' && self::photoSource($url) !== null) return $url;
        try {
            if (!Database::tableExists('team')) return '';
            $st = Database::pdo()->prepare("SELECT t.photo_url FROM team t JOIN lms_users u ON LOWER(u.email) = LOWER(t.email) WHERE u.id = ? AND t.photo_url <> '' ORDER BY t.active DESC LIMIT 1");
            $st->execute([$uid]);
            $team = trim((string) ($st->fetchColumn() ?: ''));
            return $team !== '' && self::photoSource($team) !== null ? $team : '';
        } catch (Throwable $e) { return ''; }
    }

    /** Does the member have a photo for their card? Cheap: no download. */
    public static function hasPhoto(int $uid): bool { return self::photoUrl($uid) !== ''; }

    /** The member's photo as image bytes, or null (see photoUrl and photoSource). */
    public static function cardPhoto(int $uid): ?string
    {
        $src = self::photoSource(self::photoUrl($uid));
        if ($src === null) return null;
        if ($src[0] === 'local') return is_file($src[1]) && filesize($src[1]) <= 12 * 1048576 ? (string) file_get_contents($src[1]) : null;
        if (!function_exists('curl_init')) return null;
        $ch = curl_init(class_exists('CardPhoto') ? CardPhoto::deliver($src[1]) : $src[1]);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_MAXFILESIZE => 12 * 1048576]);
        $body = curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ($code === 200 && is_string($body) && $body !== '' && strlen($body) <= 12 * 1048576) ? $body : null;
    }

    /**
     * Where a stored photo address may be read from: ['local', file path] for an image in
     * this site's uploads/cards, uploads/media or assets/img/people folders; ['remote', url]
     * on Cloudinary over https; or null for anything else.
     */
    public static function photoSource(string $url): ?array
    {
        $url = trim($url);
        if (str_contains($url, '..')) return null;
        if (preg_match('~^/(uploads/cards|uploads/media|assets/img/people)/([A-Za-z0-9_-][A-Za-z0-9._-]*\.(?:jpe?g|png|webp))$~', $url, $m)) return ['local', AV_ROOT . '/' . $m[1] . '/' . $m[2]];
        if (preg_match('~^https://res\.cloudinary\.com/[A-Za-z0-9_-]+/image/upload/[^\s?#]+$~', $url)) return ['remote', $url];
        return null;
    }

    /** What the birthday member sees about their own day, or null when it is not their birthday. */
    public static function mine(int $uid, ?string $day = null): ?array
    {
        $day = $day ?? self::today();
        if (!class_exists('Birthdays') || !Birthdays::isOn($uid, $day)) return null;
        self::ensure();
        $year = (int) substr($day, 0, 4);
        [$n, $sum] = self::giftsFor($uid, $year, 0);
        return ['shares' => self::shares($uid), 'wishes' => self::wishesFor($uid, $year), 'gifts' => $n, 'gifts_kobo' => $sum, 'year' => $year];
    }

    /**
     * The member's own shared occasions today, each with its wishes and gifts (ADR 0126).
     * An occasion they keep private is not here: nobody was asked to celebrate it.
     */
    public static function mineOccasions(int $uid, ?string $day = null): array
    {
        if (!class_exists('MemberOccasions')) return [];
        self::ensure();
        $day = $day ?? self::today();
        $year = (int) substr($day, 0, 4);
        $out = [];
        foreach (MemberOccasions::mineToday($uid, $day) as $o) {
            if (!$o['shared']) continue;
            [$n, $sum] = self::giftsFor($uid, $year, $o['id']);
            $out[] = ['occasion' => $o['id'], 'what' => MemberOccasions::what($o), 'label' => $o['label'], 'benefit' => $o['benefit'],
                      'years' => $o['year'] > 0 ? $year - $o['year'] : 0, 'wishes' => self::wishesFor($uid, $year, $o['id']), 'gifts' => $n, 'gifts_kobo' => $sum];
        }
        return $out;
    }

    /** @return array{0:int,1:int} paid gifts and their total in kobo, for one year and occasion. */
    private static function giftsFor(int $uid, int $year, int $occ): array
    {
        $st = Database::pdo()->prepare("SELECT COUNT(*), COALESCE(SUM(amount_kobo), 0) FROM birthday_gifts WHERE to_uid = ? AND year = ? AND occasion = ? AND status = 'paid'");
        $st->execute([$uid, $year, $occ]);
        [$n, $sum] = $st->fetch(PDO::FETCH_NUM) ?: [0, 0];
        return [(int) $n, (int) $sum];
    }

    /* ══ Small helpers ═══════════════════════════════════════════════════ */

    public static function naira(int $kobo): string { return '₦' . number_format(intdiv($kobo, 100)) . ($kobo % 100 ? '.' . str_pad((string) ($kobo % 100), 2, '0', STR_PAD_LEFT) : ''); }

    private static function nameOf(int $uid): string
    {
        try { $st = Database::pdo()->prepare('SELECT name FROM lms_users WHERE id = ?'); $st->execute([$uid]); return self::first((string) $st->fetchColumn()); }
        catch (Throwable $e) { return 'A member'; }
    }

    private static function bell(int $uid, string $key, string $title, string $body = '', string $url = '/portal/'): void
    {
        if (!class_exists('Notifications')) return;
        try { Notifications::push($uid, 'birthday', $title, $body, $url, $key); } catch (Throwable $e) {}
    }

    private static function no(string $error, string $code = 'invalid'): array { return ['ok' => false, 'error' => $error, 'code' => $code]; }
}
