<?php
/**
 * lib/EngageContacts.php — WhatsApp for people on the People page who have no portal account (ADR 0166).
 *
 * Member messages (lib/Engage.php) go to accounts: they read the member's choices, goals and record.
 * Many members are on the People page only, with a phone and no account, and so got nothing. They get
 * the messages that need no account:
 *
 *   affirm_team   today's published affirmation, from 06:30 Lagos time
 *   bday_team     a birthday greeting on the birthday the People record holds, from 08:00 Lagos time
 *
 * Who: an active People record, not marked as passed, with a phone WhatsApp can read, whose email has
 * no account and whose number is not already an account member's (they get the member messages).
 * Applicants and inactive NextGen Vanguards are not on the People page and are never contacted here;
 * active Vanguards have accounts and are members already.
 *
 * Every message carries a signed link that stops them, kept by phone number so a second People record
 * for the same person cannot start them again. The send log uses user_id = −team.id, so these never
 * share caps or rows with a member account.
 */
declare(strict_types=1);

final class EngageContacts
{
    public const KINDS = ['affirm_team', 'bday_team'];

    public static function ensure(): void
    {
        Engage::ensure();
        Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS engage_contact_stops (
            phone VARCHAR(20) PRIMARY KEY,
            team_id INTEGER NOT NULL DEFAULT 0,
            stopped_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
    }

    private static function people(): void
    {
        if (!function_exists('av_team_ensure')) require_once AV_ROOT . '/lib/people.php';
        av_team_ensure(Database::pdo());
    }

    /**
     * The people to reach, one per number.
     * @return list<array{id:int, name:string, phone:string, birthday:string}>  phone in +E.164
     */
    public static function list(): array
    {
        self::ensure(); self::people();
        if (class_exists('MemberRoster')) MemberRoster::ensure();
        $pdo = Database::pdo();
        $accounts = []; $memberPhones = [];
        foreach ($pdo->query('SELECT LOWER(email) FROM lms_users')->fetchAll(PDO::FETCH_COLUMN) as $e) $accounts[trim((string) $e)] = true;
        /* A number an account already uses (its profile, or a People record with the account's email) gets the member messages instead. */
        foreach ($pdo->query("SELECT phone FROM member_profiles WHERE phone <> ''")->fetchAll(PDO::FETCH_COLUMN) as $ph)
            if (($e = EngageChannels::e164((string) $ph)) !== null) $memberPhones[$e] = true;
        $stopped = array_flip(array_map('strval', $pdo->query('SELECT phone FROM engage_contact_stops')->fetchAll(PDO::FETCH_COLUMN)));
        $out = []; $seen = [];
        $late = Database::columnExists('team', 'late') ? ' AND late = 0' : '';
        $rows = $pdo->query("SELECT id, name, email, phone, birthday FROM team WHERE active = 1$late AND phone <> '' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $t) {
            $email = strtolower(trim((string) $t['email']));
            if ($email !== '' && isset($accounts[$email]) && ($e = EngageChannels::e164((string) $t['phone'])) !== null) $memberPhones[$e] = true;
        }
        foreach ($rows as $t) {
            $email = strtolower(trim((string) $t['email']));
            if ($email !== '' && isset($accounts[$email])) continue;
            $e = EngageChannels::e164((string) $t['phone']);
            if ($e === null || isset($memberPhones[$e]) || isset($stopped[$e]) || isset($seen[$e])) continue;
            $seen[$e] = true;
            $out[] = ['id' => (int) $t['id'], 'name' => (string) $t['name'], 'phone' => $e, 'birthday' => (string) $t['birthday']];
        }
        return $out;
    }

    /** For the Studio: how many People-only contacts WhatsApp reaches, and how many stopped. */
    public static function counts(): array
    {
        self::ensure();
        return ['contacts' => count(self::list()), 'stopped' => (int) Database::pdo()->query('SELECT COUNT(*) FROM engage_contact_stops')->fetchColumn()];
    }

    /* ── The stop link ─────────────────────────────────────────────── */

    private static function key(): string
    {
        $k = (string) Database::metaGet('engage_contact_key');
        if (strlen($k) < 32) { $k = bin2hex(random_bytes(24)); Database::metaSet('engage_contact_key', $k); }
        return $k;
    }

    public static function token(int $teamId, string $phone): string
    {
        return $teamId . '.' . substr(hash_hmac('sha256', $teamId . '|' . $phone, self::key()), 0, 32);
    }

    public static function stopUrl(int $teamId, string $phone): string
    {
        $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
        return $site . '/portal/wa-stop.php?t=' . rawurlencode(self::token($teamId, $phone));
    }

    /** The People record and number a stop token names, or null when it is not one we signed. */
    public static function verify(string $token): ?array
    {
        if (!preg_match('/^(\d{1,9})\.([a-f0-9]{32})$/', $token, $m)) return null;
        self::ensure(); self::people();
        $st = Database::pdo()->prepare('SELECT id, phone FROM team WHERE id = ?');
        $st->execute([(int) $m[1]]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) return null;
        $e = EngageChannels::e164((string) $t['phone']);
        if ($e === null || !hash_equals(self::token((int) $t['id'], $e), $token)) return null;
        return ['id' => (int) $t['id'], 'phone' => $e];
    }

    /** Stop every WhatsApp to the number this token names. Idempotent. */
    public static function stop(string $token): bool
    {
        $c = self::verify($token);
        if (!$c) return false;
        $pdo = Database::pdo();
        $chk = $pdo->prepare('SELECT 1 FROM engage_contact_stops WHERE phone = ?');
        $chk->execute([$c['phone']]);
        if (!$chk->fetchColumn()) $pdo->prepare('INSERT INTO engage_contact_stops (phone, team_id, stopped_at) VALUES (?, ?, ?)')->execute([$c['phone'], $c['id'], Engage::stamp()]);
        return true;
    }

    /* ── Sending ───────────────────────────────────────────────────── */

    /**
     * One tick: today's affirmation and birthday greetings to People-only contacts.
     * Runs after the members, inside the same budget. @return int messages handed to the provider
     */
    public static function run(DateTimeImmutable $hq, array &$budget): int
    {
        if (!EngageChannels::available('whatsapp') || $budget['left'] <= 0) return 0;
        $day = $hq->format('Y-m-d'); $hm = $hq->format('H:i');
        $ed = null;
        if ($hm >= Engage::AFFIRM_DEFAULT_AT && $hm >= Engage::PUBLISH_AT) {
            $e = Engage::edition($day, true);
            if ($e && ($e['published_at'] ?? '') !== '') $ed = $e;
        }
        $bday = $hm >= Engage::BIRTHDAY_AT;
        if (!$ed && !$bday) return 0;
        $n = 0;
        foreach (self::list() as $c) {
            if ($budget['left'] - $n <= 0) break;
            $stop = self::stopUrl($c['id'], $c['phone']);
            $base = ['phone' => $c['phone'], 'email' => '', 'url' => $stop, 'wa_cta' => 'To stop these messages:'];
            if ($bday && $budget['left'] - $n > 0 && $c['birthday'] !== '' && substr($c['birthday'], -5) === $hq->format('m-d')) {
                $first = Engage::firstName($c['name']);
                $text = 'Everyone at Afrovanguard celebrates you today. May your new year bring strength, joy and good work, and may you keep rising bold.';
                $n += self::one('bday_team', $day, $c, $base + ['title' => 'Happy birthday, ' . $first, 'text' => $text, 'wa' => $text], $hq);
            }
            if ($ed && $budget['left'] - $n > 0) {
                $wa = trim((string) $ed['body'] . (($ed['action_line'] ?? '') !== '' ? ' ' . $ed['action_line'] : ''));
                $n += self::one('affirm_team', $day, $c, $base + ['title' => 'Today’s affirmation', 'text' => $wa, 'wa' => $wa], $hq);
            }
        }
        $budget['left'] -= $n;
        return $n;
    }

    /** Send one message to one contact, once, within the WhatsApp limits. @return int 1 when handed over */
    private static function one(string $kind, string $ref, array $c, array $msg, DateTimeImmutable $hq): int
    {
        $uid = -$c['id'];
        $db = Database::pdo();
        $st = $db->prepare("SELECT ok, attempts, retry_at, code FROM engage_sends WHERE kind = ? AND ref = ? AND user_id = ? AND channel = 'whatsapp'");
        $st->execute([$kind, $ref, $uid]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($row && ((int) $row['ok'] === 1 || in_array((string) $row['code'], ['queued', 'leased'], true)
            || (int) $row['attempts'] >= EngageGuard::maxFor((string) $row['code']) || (string) $row['retry_at'] === '' || (string) $row['retry_at'] > Engage::stamp())) return 0;
        /* Uncapped like the members' daily affirmation and birthday (ADR 0155, 0109); the per-minute, per-person and daily-tier limits still hold. */
        if (!EngageGuard::check('whatsapp', $uid, 'active', $hq, false, false)['ok']) return 0;
        if ($row) $db->prepare("UPDATE engage_sends SET attempts = attempts + 1, retry_at = '', sent_at = ? WHERE kind = ? AND ref = ? AND user_id = ? AND channel = 'whatsapp'")->execute([Engage::stamp(), $kind, $ref, $uid]);
        else $db->prepare("INSERT INTO engage_sends (kind, ref, user_id, channel, ok, attempts, sent_at) VALUES (?, ?, ?, 'whatsapp', 0, 1, ?)")->execute([$kind, $ref, $uid, Engage::stamp()]);
        if (Engage::deliveryMode() === 'worker') {
            $job = ['to' => $c['phone'], 'title' => EngageChannels::waParam((string) $msg['title']), 'text' => EngageChannels::waBody($msg)];
            $db->prepare("UPDATE engage_sends SET code = 'queued', payload = ? WHERE kind = ? AND ref = ? AND user_id = ? AND channel = 'whatsapp'")
               ->execute([json_encode($job, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $kind, $ref, $uid]);
            return 1;
        }
        $r = EngageChannels::send('whatsapp', $msg + ['kind' => $kind]);
        Engage::logResult($kind, $ref, $uid, 'whatsapp', $r, $row ? (int) $row['attempts'] + 1 : 1);
        return 1;
    }
}
