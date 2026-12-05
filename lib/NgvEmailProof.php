<?php
/**
 * NgvEmailProof — prove the email address before the NGV form, as the
 * CACENTRE intern form does (cac EmailVerify).
 *
 *   • send(): a 6-digit code to the address. Only an HMAC of it is stored,
 *     bound to the address; it lives 15 minutes. At most 5 codes an hour to
 *     one address and 15 an hour from one network. A new code replaces the old.
 *   • check(): 5 tries a code. The try is claimed (attempts + 1, capped in the
 *     WHERE) before the comparison, so guesses sent at once cannot all be
 *     compared. A right code is spent once.
 *   • On success a signed proof (address and expiry, HMAC with the site
 *     secret) lives 2 hours in a cookie scoped to /academy/ngv/. The form's
 *     email field is then read-only, and the server files the PROVED address,
 *     whatever is posted.
 *
 * Why: an application, the guarantor's email, two referees' emails and every
 * later notice go to this address. A typo sent all of them to a stranger.
 */
declare(strict_types=1);

final class NgvEmailProof
{
    public const COOKIE = 'ngv_ev';
    public const CODE_TTL = 900;
    public const PROOF_TTL = 7200;
    public const TRIES = 5;
    public const PER_ADDRESS_HOUR = 5;
    public const PER_IP_HOUR = 15;
    /** The last code sent, in a command-line run only (the tests). */
    public static string $lastCode = '';

    public static function ensure(): void
    {
        static $done = false;
        if ($done) return;
        Database::execSchema(NgvDb::pdo(), "CREATE TABLE IF NOT EXISTS ngv_email_codes (
          id         INTEGER PRIMARY KEY AUTOINCREMENT,
          email      VARCHAR(160) NOT NULL DEFAULT '',
          code_hmac  VARCHAR(64) NOT NULL DEFAULT '',
          attempts   INTEGER NOT NULL DEFAULT 0,
          spent      INTEGER NOT NULL DEFAULT 0,
          expires_at VARCHAR(19) NOT NULL DEFAULT '',
          created_at VARCHAR(19) NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_ngv_ev_email ON ngv_email_codes (email, spent)");
        $done = true;
    }

    private static function secret(): string { return function_exists('av_secret') ? av_secret() : 'ngv-email-proof'; }
    private static function norm(string $e): string { return mb_strtolower(trim($e)); }
    private static function mac(string $email, string $code): string { return hash_hmac('sha256', 'ngv-ev|' . self::norm($email) . '|' . $code, self::secret()); }

    /**
     * Email a code. ['ok'=>true] or ['ok'=>false,'error'=>…].
     */
    public static function send(string $email, string $ip = ''): array
    {
        $email = self::norm($email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'Enter a valid email address.'];
        self::ensure();
        $p = NgvDb::pdo();
        $hourAgo = gmdate('Y-m-d H:i:s', time() - 3600);
        $st = $p->prepare('SELECT COUNT(*) FROM ngv_email_codes WHERE email = ? AND created_at > ?');
        $st->execute([$email, $hourAgo]);
        if ((int) $st->fetchColumn() >= self::PER_ADDRESS_HOUR) return ['ok' => false, 'error' => 'We have sent several codes to that address already. Check your inbox and spam folder, or try again in an hour.'];
        if (function_exists('av_rate_ok_for') && !av_rate_ok_for('ngv_ev_ip', $ip !== '' ? $ip : (function_exists('av_client_ip') ? av_client_ip() : '0'), self::PER_IP_HOUR, 3600)) {
            return ['ok' => false, 'error' => 'Too many codes asked for from here. Please try again in an hour.'];
        }
        $p->prepare('UPDATE ngv_email_codes SET spent = 1 WHERE email = ? AND spent = 0')->execute([$email]);
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $now = time();
        $p->prepare('INSERT INTO ngv_email_codes (email, code_hmac, expires_at, created_at) VALUES (?,?,?,?)')
          ->execute([$email, self::mac($email, $code), gmdate('Y-m-d H:i:s', $now + self::CODE_TTL), gmdate('Y-m-d H:i:s', $now)]);
        if (class_exists('Mailer')) {
            try {
                @Mailer::send($email, $code . ' is your NextGen Vanguard code', Mailer::shell('Your code',
                    ['Enter this code on the NextGen Vanguard form to confirm this is your email address:',
                     '<p style="font-size:28px;letter-spacing:6px;font-weight:800;margin:8px 0">' . $code . '</p>',
                     'It works for ' . (int) (self::CODE_TTL / 60) . ' minutes. If you did not ask for it, you can ignore this email.'],
                    null, 'Your NextGen Vanguard code', ['eyebrow' => 'NextGen Vanguard']));
            } catch (Throwable $e) { error_log('[ngv] email code: ' . $e->getMessage()); }
        }
        if (PHP_SAPI === 'cli') self::$lastCode = $code;   // the test suite reads it; a web request never does
        return ['ok' => true];
    }

    /** Check a code. On success, a signed proof to keep. */
    public static function check(string $email, string $code): array
    {
        $email = self::norm($email);
        $code = (string) preg_replace('/\D/', '', $code);
        if (strlen($code) !== 6) return ['ok' => false, 'error' => 'Enter the 6-digit code from the email.'];
        self::ensure();
        $p = NgvDb::pdo();
        $st = $p->prepare('SELECT * FROM ngv_email_codes WHERE email = ? AND spent = 0 AND expires_at > ? ORDER BY id DESC LIMIT 1');
        $st->execute([$email, gmdate('Y-m-d H:i:s')]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return ['ok' => false, 'error' => 'That code has run out. Ask for a new one.'];
        $claim = $p->prepare('UPDATE ngv_email_codes SET attempts = attempts + 1 WHERE id = ? AND spent = 0 AND attempts < ?');
        $claim->execute([(int) $row['id'], self::TRIES]);
        if ($claim->rowCount() !== 1) {
            $p->prepare('UPDATE ngv_email_codes SET spent = 1 WHERE id = ?')->execute([(int) $row['id']]);
            return ['ok' => false, 'error' => 'Too many wrong tries. Ask for a new code.'];
        }
        if (!hash_equals((string) $row['code_hmac'], self::mac($email, $code))) return ['ok' => false, 'error' => 'That code is not right. Check the latest email we sent.'];
        $spend = $p->prepare('UPDATE ngv_email_codes SET spent = 1 WHERE id = ? AND spent = 0');
        $spend->execute([(int) $row['id']]);
        if ($spend->rowCount() !== 1) return ['ok' => false, 'error' => 'That code has been used. Ask for a new one.'];
        return ['ok' => true, 'proof' => self::sign($email, time() + self::PROOF_TTL)];
    }

    public static function sign(string $email, int $exp): string
    {
        $body = base64_encode(self::norm($email)) . '.' . $exp;
        return $body . '.' . hash_hmac('sha256', 'ngv-ev-proof|' . $body, self::secret());
    }

    /** The address a proof proves, or '' (bad signature, expired, malformed). */
    public static function proven(string $proof): string
    {
        $parts = explode('.', $proof);
        if (count($parts) !== 3 || !ctype_digit($parts[1])) return '';
        if (!hash_equals(hash_hmac('sha256', 'ngv-ev-proof|' . $parts[0] . '.' . $parts[1], self::secret()), $parts[2])) return '';
        if ((int) $parts[1] < time()) return '';
        $email = (string) base64_decode($parts[0], true);
        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
    }

    public static function keep(string $proof): void
    {
        if (headers_sent()) return;
        @setcookie(self::COOKIE, $proof, ['expires' => time() + self::PROOF_TTL, 'path' => '/academy/ngv/', 'secure' => !empty($_SERVER['HTTPS']), 'httponly' => true, 'samesite' => 'Lax']);
        $_COOKIE[self::COOKIE] = $proof;
    }

    public static function forget(): void
    {
        if (!headers_sent()) @setcookie(self::COOKIE, '', ['expires' => time() - 3600, 'path' => '/academy/ngv/', 'httponly' => true, 'samesite' => 'Lax']);
        unset($_COOKIE[self::COOKIE]);
    }
}
