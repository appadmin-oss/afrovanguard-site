<?php
/**
 * lib/EngageGuard.php — keeps member messages inside every limit that costs money, trust or delivery.
 *
 * Asked before each send on each channel (check), told after (after). "later" means not now, try on a
 * later tick: nothing is dropped, it waits. "skip" means this channel is not used for this message.
 *
 *   Quiet hours        broadcasts and welcome messages wait outside AV_ENGAGE_QUIET (21-07) in the
 *                      member's own zone. The affirmation keeps the time the member chose.
 *   SMS window         08:00–20:00 Lagos: MTN does not deliver promotional SMS on the generic route at night.
 *   Paid cap           SMS + WhatsApp a member gets in 7 days, by engagement level (EngageLevels::POLICY).
 *                      Past it the message still reaches them by portal and email.
 *   WhatsApp           AV_ENGAGE_WA_DAILY different members in 24h (Meta's messaging tier),
 *                      AV_ENGAGE_WA_RPM a minute (Kapso's plan), 6 s between two messages to one
 *                      member (Meta error 131056), 24 h after Meta's marketing cap (131049),
 *                      a minute's pause on HTTP 429.
 *   SMS                AV_ENGAGE_SMS_RPM a minute, a minute's pause on 429.
 */
declare(strict_types=1);

final class EngageGuard
{
    public const PAID = ['sms', 'whatsapp'];
    public const RETRY_CODES = ['429', '131056', '131049', 'net', '5xx', 'smtp'];
    /** The mail server refused the login (Gmail: "Too many login attempts"): ours, not the reader's. Tried again
        after a pause, up to this many times, since it clears on its own. */
    public const SMTP_ATTEMPTS = 8;
    public const EMAIL_PAUSE = 1800;
    /** Emails sent in this cron tick: each is a fresh SMTP login, and too many in a burst locks the account. */
    public static int $emailTick = 0;
    public const MAX_ATTEMPTS = 3;

    private static function cfgInt(string $k, int $def, int $min, int $max): int
    {
        $v = getenv($k);
        if ($v === false || $v === '') $v = defined($k) ? (string) constant($k) : '';
        $v = trim((string) $v);
        return $v === '' || !ctype_digit($v) ? $def : max($min, min($max, (int) $v));
    }

    /** [startHour, endHour] of quiet hours, e.g. [21, 7]. */
    public static function quiet(): array
    {
        $v = getenv('AV_ENGAGE_QUIET');
        if ($v === false || $v === '') $v = defined('AV_ENGAGE_QUIET') ? (string) constant('AV_ENGAGE_QUIET') : '';
        if (preg_match('/^\s*(\d{1,2})\s*-\s*(\d{1,2})\s*$/', (string) $v, $m) && (int) $m[1] < 24 && (int) $m[2] < 24) return [(int) $m[1], (int) $m[2]];
        return [21, 7];
    }

    public static function inQuiet(DateTimeImmutable $local): bool
    {
        [$a, $b] = self::quiet();
        $h = (int) $local->format('G');
        return $a > $b ? ($h >= $a || $h < $b) : ($h >= $a && $h < $b);
    }

    private static function since(int $seconds): string { return gmdate('Y-m-d H:i:s', Engage::nowTs() - $seconds); }

    private static function count(string $sql, array $args): int
    {
        $st = Database::pdo()->prepare($sql); $st->execute($args);
        return (int) $st->fetchColumn();
    }

    public static function pausedUntil(string $ch): int { return (int) Database::metaGet('engage_pause_' . $ch); }

    /** The most attempts a send gets: more when the mail server, not the address, was the trouble. */
    public static function maxFor(string $code): int { return $code === 'smtp' ? self::SMTP_ATTEMPTS : self::MAX_ATTEMPTS; }

    /** Did the mail server refuse our login or throttle us (not a bad address)? */
    public static function smtpBlocked(array $r): bool
    {
        return empty($r['ok']) && (bool) preg_match('/Could not authenticate|Too many login attempts|Password command failed|Daily user sending limit|\b(421|454)\b|5\.4\.5|SMTP connect\(\) failed/i', (string) ($r['error'] ?? ''));
    }

    /** May one more email go now? Not while the mail server has us paused, and at most AV_ENGAGE_EMAIL_PER_TICK a tick. */
    /** Whether this tick could still send an email, without taking a place (EngageGuard::emailGate takes one). */
    public static function emailRoom(): bool
    {
        return self::pausedUntil('email') <= Engage::nowTs() && self::$emailTick < self::cfgInt('AV_ENGAGE_EMAIL_PER_TICK', 25, 1, 1000);
    }

    public static function emailGate(): bool
    {
        if (self::pausedUntil('email') > Engage::nowTs()) return false;
        if (self::$emailTick >= self::cfgInt('AV_ENGAGE_EMAIL_PER_TICK', 25, 1, 1000)) return false;
        self::$emailTick++;
        return true;
    }

    /** Emails the mail server refused (logged as final before this rule) are tried again: within two days, once each. */
    public static function requeueSmtp(): int
    {
        Engage::ensure();
        $at = gmdate('Y-m-d H:i:s', max(Engage::nowTs(), self::pausedUntil('email')));
        $st = Database::pdo()->prepare("UPDATE engage_sends SET code = 'smtp', retry_at = ? WHERE channel = 'email' AND ok = 0 AND code = '' AND sent_at >= ?
            AND (error LIKE '%Could not authenticate%' OR error LIKE '%Too many login attempts%' OR error LIKE '%Password command failed%')");
        $st->execute([$at, self::since(2 * 86400)]);
        return $st->rowCount();
    }

    /**
     * @param bool $quiet   whether quiet hours apply to this kind of message
     * @param bool $capped  whether the member's weekly SMS/WhatsApp cap applies (not to the birthday greeting, ADR 0109)
     * @return array{ok:bool, wait:string, why:string}  wait: '' (go) | 'later' | 'skip'
     */
    public static function check(string $ch, int $uid, string $level, DateTimeImmutable $local, bool $quiet, bool $capped = true): array
    {
        $go = ['ok' => true, 'wait' => '', 'why' => ''];
        if ($quiet && self::inQuiet($local)) return ['ok' => false, 'wait' => 'later', 'why' => 'quiet hours'];
        if ($ch === 'email' && !self::emailGate()) return ['ok' => false, 'wait' => 'later', 'why' => 'email paused or this tick’s share sent'];
        if (!in_array($ch, self::PAID, true)) return $go;

        if ($ch === 'sms') {
            $h = (int) Engage::at(Engage::HQ_TZ)->format('G');
            if ($h < 8 || $h >= 20) return ['ok' => false, 'wait' => 'later', 'why' => 'SMS goes 08:00–20:00 Lagos time'];
        }
        $cap = (int) (EngageLevels::policy($level)['paid'] ?? 2);
        /* Sends handed to the Worker count as sent (code queued or leased until it reports back), or one tick could pass the caps. */
        /* The daily affirmation on WhatsApp sits outside the cap and does not use it up (ADR 0155). */
        $paid = self::count("SELECT COUNT(*) FROM engage_sends WHERE user_id = ? AND (ok = 1 OR code IN ('queued','leased')) AND channel IN ('sms','whatsapp')
            AND NOT (kind = 'affirm' AND channel = 'whatsapp') AND sent_at >= ?", [$uid, self::since(7 * 86400)]);
        if ($capped && $paid >= $cap) return ['ok' => false, 'wait' => 'skip', 'why' => 'weekly SMS/WhatsApp cap for this member'];

        if (self::pausedUntil($ch) > Engage::nowTs()) return ['ok' => false, 'wait' => 'later', 'why' => 'provider asked us to slow down'];
        $rpm = $ch === 'sms' ? self::cfgInt('AV_ENGAGE_SMS_RPM', 100, 1, 10000) : self::cfgInt('AV_ENGAGE_WA_RPM', 100, 1, 10000);
        if (self::count('SELECT COUNT(*) FROM engage_sends WHERE channel = ? AND sent_at >= ?', [$ch, self::since(60)]) >= $rpm) return ['ok' => false, 'wait' => 'later', 'why' => 'per-minute limit'];

        if ($ch === 'whatsapp') {
            if (self::count("SELECT COUNT(*) FROM engage_sends WHERE user_id = ? AND channel = 'whatsapp' AND sent_at >= ?", [$uid, self::since(6)]) > 0) return ['ok' => false, 'wait' => 'later', 'why' => '6 seconds between two messages to one person'];
            if (self::count("SELECT COUNT(*) FROM engage_sends WHERE user_id = ? AND channel = 'whatsapp' AND code = '131049' AND sent_at >= ?", [$uid, self::since(86400)]) > 0) return ['ok' => false, 'wait' => 'later', 'why' => 'Meta’s per-person cap: wait a day'];
            $already = self::count("SELECT COUNT(*) FROM engage_sends WHERE user_id = ? AND channel = 'whatsapp' AND (ok = 1 OR code IN ('queued','leased')) AND sent_at >= ?", [$uid, self::since(86400)]) > 0;
            if (!$already) {
                $people = self::count("SELECT COUNT(DISTINCT user_id) FROM engage_sends WHERE channel = 'whatsapp' AND (ok = 1 OR code IN ('queued','leased')) AND sent_at >= ?", [self::since(86400)]);
                if ($people >= self::cfgInt('AV_ENGAGE_WA_DAILY', 250, 1, 1000000)) return ['ok' => false, 'wait' => 'later', 'why' => 'WhatsApp daily tier reached'];
            }
        }
        return $go;
    }

    /** Learn from a provider's answer. Returns the retry time ('' = do not retry). */
    public static function after(string $ch, array $r, int $attempts): string
    {
        if (!empty($r['ok'])) return '';
        $code = (string) ($r['code'] ?? '');
        if ($code === '' && preg_match('/^HTTP 5\d\d/', (string) $r['error'])) $code = '5xx';
        if ($code === '' && $ch === 'email' && self::smtpBlocked($r)) $code = 'smtp';
        if ($code === '' && preg_match('/^(HTTP 0|Could not|Failed to connect|Operation timed out|Connection)/i', (string) $r['error'])) $code = 'net';
        if ($code === 'smtp') Database::metaSet('engage_pause_email', (string) (Engage::nowTs() + self::EMAIL_PAUSE));
        if ($code === '429') {
            Database::metaSet('engage_pause_' . $ch, (string) (Engage::nowTs() + 60));
            if (class_exists('Notifications') === false) error_log('[engage] ' . $ch . ' rate limited: pausing a minute');
        }
        if (!in_array($code, self::RETRY_CODES, true) || $attempts >= self::maxFor($code)) return '';
        $wait = match ($code) { '131049' => 86400, '131056' => 30, '429' => 90, 'smtp' => self::EMAIL_PAUSE, default => 300 * $attempts };
        return gmdate('Y-m-d H:i:s', Engage::nowTs() + $wait);
    }

    /** Has WhatsApp reached its daily tier (distinct people reached in 24 hours)? A one-day message
        (the season's greeting) goes by email instead rather than wait for a tomorrow it does not have. */
    public static function waDailyFull(): bool
    {
        return self::count("SELECT COUNT(DISTINCT user_id) FROM engage_sends WHERE channel = 'whatsapp' AND ok = 1 AND sent_at >= ?", [self::since(86400)])
            >= self::cfgInt('AV_ENGAGE_WA_DAILY', 250, 1, 1000000);
    }

    /** For the Studio: today's use against each limit. */
    public static function usage(): array
    {
        Engage::ensure();
        return [
            'whatsapp_people_24h' => self::count("SELECT COUNT(DISTINCT user_id) FROM engage_sends WHERE channel = 'whatsapp' AND ok = 1 AND sent_at >= ?", [self::since(86400)]),
            'whatsapp_daily_cap' => self::cfgInt('AV_ENGAGE_WA_DAILY', 250, 1, 1000000),
            'whatsapp_rpm' => self::cfgInt('AV_ENGAGE_WA_RPM', 100, 1, 10000),
            'sms_24h' => self::count("SELECT COUNT(*) FROM engage_sends WHERE channel = 'sms' AND ok = 1 AND sent_at >= ?", [self::since(86400)]),
            'sms_rpm' => self::cfgInt('AV_ENGAGE_SMS_RPM', 100, 1, 10000),
            'paused' => array_values(array_filter(self::PAID, static fn($c) => self::pausedUntil($c) > Engage::nowTs())),
            'waiting_retry' => self::count("SELECT COUNT(*) FROM engage_sends WHERE ok = 0 AND retry_at <> '' AND attempts < ?", [self::MAX_ATTEMPTS]),
            'quiet' => vsprintf('%02d:00–%02d:00', self::quiet()),
        ];
    }
}
