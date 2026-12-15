<?php
/**
 * lib/FormGuard.php — protection for the public forms (contact, mentor sign-up, Diary
 * subscribe and comments, birthday wishes, NGV registration, summit tickets).
 *
 * One call before a form does anything: FormGuard::check($form, $fields). It answers
 *   pass     go ahead;
 *   held     keep it for a person to release in Studio → Form protection (nothing is sent);
 *   blocked  drop it, but answer as if it worked (silent), so the sender learns nothing;
 *   limited  too many tries: say "wait", honestly.
 *
 * Layers, cheapest first (what the anti-spam literature and Cloudflare/OWASP advise):
 *   1. Honeypot field filled.
 *   2. Block list kept by staff: IP or CIDR range (v4 and v6), email, email domain, phone,
 *      name, phrase in the text, country (Cloudflare CF-IPCountry). Entries can expire.
 *   3. Rate limits per IP per form, per IP across forms, per email per form.
 *   4. Automatic blocks: an IP or email refused 5 times in 24 h is blocked for 7 days.
 *   5. Cloudflare Turnstile, when AV_TURNSTILE_SECRET is set (AV_FORMGUARD_TURNSTILE =
 *      required | score). Tor exits and VPNs are left to Turnstile, not guessed at.
 *   6. A score from the content: links, URL shorteners, spam phrases, the same text sent
 *      before, a form filled faster than a person can, disposable email domains.
 * 'never_drop' => true turns any refusal except the honeypot into a hold. The safeguarding
 * report form does not call FormGuard at all (ADR 0012): a report must never wait in a queue.
 * Every decision is logged (form_events, 30 days); IPs are kept only as long as that. The
 * daily cron prunes them (tasks/cron.php), so the promise holds on a quiet site too.
 * How to run it: docs/form-protection.md.
 */
declare(strict_types=1);

final class FormGuard
{
    public const KINDS = ['ip', 'email', 'domain', 'phone', 'name', 'phrase', 'country'];
    public const HOLD_AT = 5;
    public const BLOCK_AT = 9;
    public const KEEP_DAYS = 30;
    public const SHORTENERS = ['share.google', 'g.co', 'bit.ly', 'tinyurl.com', 't.co', 'goo.gl', 'is.gd', 'cutt.ly', 'rb.gy', 'shorturl.at', 'ow.ly', 'tiny.cc', 'rebrand.ly'];
    public const DISPOSABLE = ['mailinator.com', 'guerrillamail.com', '10minutemail.com', 'tempmail.com', 'temp-mail.org', 'yopmail.com', 'sharklasers.com', 'trashmail.com', 'getnada.com', 'dispostable.com', 'maildrop.cc', 'throwawaymail.com', 'fakeinbox.com', 'mohmal.com'];
    public const PHRASES = ['seo service', 'backlink', 'rank your website', 'first page of google', 'guest post', 'crypto', 'bitcoin', 'forex', 'binary option', 'casino', 'betting tips', 'loan offer', 'viagra', 'cialis', 'web design service', 'increase your traffic', 'whatsapp me on', 'contact me on telegram', 'investment opportunity', 'dear sir/madam', 'unsubscribe from future', 'buy followers', 'adult', 'escort'];

    /** Tests: fn(string $token, string $ip): bool. */
    public static $turnstile = null;
    public static ?string $ipOverride = null;
    /** Tests: the country as if Cloudflare had said it. */
    public static ?string $countryOverride = null;
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        $pdo = Database::pdo();
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS form_blocks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            kind VARCHAR(10) NOT NULL DEFAULT '',
            value VARCHAR(200) NOT NULL DEFAULT '',
            note VARCHAR(300) NOT NULL DEFAULT '',
            expires_at VARCHAR(32) NOT NULL DEFAULT '',
            created_by VARCHAR(160) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            hits INTEGER NOT NULL DEFAULT 0,
            last_hit_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS form_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            form VARCHAR(40) NOT NULL DEFAULT '',
            verdict VARCHAR(10) NOT NULL DEFAULT '',
            score INTEGER NOT NULL DEFAULT 0,
            reasons VARCHAR(500) NOT NULL DEFAULT '',
            ip VARCHAR(64) NOT NULL DEFAULT '',
            country VARCHAR(4) NOT NULL DEFAULT '',
            email VARCHAR(254) NOT NULL DEFAULT '',
            name VARCHAR(120) NOT NULL DEFAULT '',
            text_hash VARCHAR(64) NOT NULL DEFAULT '',
            summary VARCHAR(400) NOT NULL DEFAULT '',
            payload TEXT,
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            released_at VARCHAR(32) NOT NULL DEFAULT '',
            released_by VARCHAR(160) NOT NULL DEFAULT ''
        )");
        foreach (['CREATE INDEX IF NOT EXISTS ix_form_blocks_kind ON form_blocks(kind, value)',
                  'CREATE INDEX IF NOT EXISTS ix_form_events_at ON form_events(created_at)',
                  'CREATE INDEX IF NOT EXISTS ix_form_events_ip ON form_events(ip, created_at)',
                  'CREATE INDEX IF NOT EXISTS ix_form_events_hash ON form_events(text_hash)'] as $ix) { try { Database::execSchema($pdo, $ix); } catch (Throwable $e) {} }
    }

    private static function cfg(string $k, string $d = ''): string
    {
        $v = getenv($k);
        if ($v === false || $v === '') $v = defined($k) ? (string) constant($k) : '';
        return trim((string) $v) !== '' ? trim((string) $v) : $d;
    }

    private static function now(): string { return gmdate('Y-m-d H:i:s'); }
    private static function ago(int $s): string { return gmdate('Y-m-d H:i:s', time() - $s); }

    public static function ip(): string
    {
        if (self::$ipOverride !== null) return self::$ipOverride;
        return function_exists('av_client_ip') ? (string) av_client_ip() : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }

    /**
     * The sender's country from Cloudflare's CF-IPCountry header, believed only when the request
     * came through Cloudflare (or a proxy in AV_TRUSTED_PROXIES). Sent straight to the origin,
     * anyone can type that header, and a country block would be one header away from useless.
     */
    public static function country(): string
    {
        if (self::$countryOverride !== null) return self::$countryOverride;
        $peer = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if (!function_exists('av_peer_is_proxy') || !av_peer_is_proxy($peer)) return '';
        return strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string) ($_SERVER['HTTP_CF_IPCOUNTRY'] ?? '')), 0, 2));
    }

    /** Is $ip inside $range (an address or a CIDR, v4 or v6)? */
    public static function ipMatches(string $ip, string $range): bool
    {
        $range = trim($range);
        if ($range === '' || $ip === '') return false;
        if (!str_contains($range, '/')) return strcasecmp($ip, $range) === 0;
        [$net, $bits] = explode('/', $range, 2);
        $a = @inet_pton($ip); $b = @inet_pton($net);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) return false;
        $bits = max(0, min(strlen($a) * 8, (int) $bits));
        $bytes = intdiv($bits, 8); $rem = $bits % 8;
        if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) return false;
        if ($rem === 0) return true;
        $mask = (0xFF << (8 - $rem)) & 0xFF;
        return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
    }

    private static function digits(string $s): string { return (string) preg_replace('/\D+/', '', $s); }

    /** The block entry this submission hits, or null. */
    public static function blockedBy(array $f): ?array
    {
        self::ensure();
        $now = self::now();
        $rows = Database::pdo()->query("SELECT * FROM form_blocks WHERE expires_at = '' OR expires_at > '" . $now . "'")->fetchAll(PDO::FETCH_ASSOC);
        $email = strtolower(trim((string) ($f['email'] ?? '')));
        $domain = str_contains($email, '@') ? substr($email, strrpos($email, '@') + 1) : '';
        $name = mb_strtolower(trim(preg_replace('/\s+/', ' ', (string) ($f['name'] ?? ''))));
        $phone = self::digits((string) ($f['phone'] ?? ''));
        $text = mb_strtolower((string) ($f['text'] ?? ''));
        $ip = self::ip(); $cc = self::country();
        foreach ($rows as $r) {
            $v = mb_strtolower(trim((string) $r['value']));
            $hit = match ($r['kind']) {
                'ip' => self::ipMatches($ip, $v),
                'email' => $email !== '' && $email === $v,
                'domain' => $domain !== '' && ($domain === ltrim($v, '@') || str_ends_with($domain, '.' . ltrim($v, '@'))),
                'phone' => $phone !== '' && strlen(self::digits($v)) >= 7 && str_ends_with($phone, substr(self::digits($v), -10)),
                'name' => $name !== '' && $name === $v,
                'phrase' => $v !== '' && ($text !== '' && str_contains($text, $v) || ($name !== '' && str_contains($name, $v))),
                'country' => $cc !== '' && strtoupper($v) === $cc,
                default => false,
            };
            if ($hit) {
                Database::pdo()->prepare('UPDATE form_blocks SET hits = hits + 1, last_hit_at = ? WHERE id = ?')->execute([$now, $r['id']]);
                return $r;
            }
        }
        return null;
    }

    private static function count(string $sql, array $a): int { $st = Database::pdo()->prepare($sql); $st->execute($a); return (int) $st->fetchColumn(); }

    private static function turnstileOk(string $token, string $ip): bool
    {
        if (is_callable(self::$turnstile)) return (bool) (self::$turnstile)($token, $ip);
        if ($token === '' || !function_exists('curl_init')) return false;
        $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_POSTFIELDS => http_build_query(['secret' => self::cfg('AV_TURNSTILE_SECRET'), 'response' => $token, 'remoteip' => $ip])]);
        $out = curl_exec($ch); curl_close($ch);
        $j = json_decode(is_string($out) ? $out : '', true);
        return !empty($j['success']);
    }

    /**
     * $f: email, name, phone, text (the message, joined), hp (honeypot value),
     *     ms (milliseconds the page was open before sending, from assets/site/avshield.js),
     *     turnstile (the Turnstile token), payload (array kept for a held submission).
     * $opt: per_ip_hour (default 6), per_email_day (default 4), never_drop (bool), no_score (bool).
     * @return array{verdict:string, ok:bool, silent:bool, reasons:array, score:int, id:int, message:string}
     */
    public static function check(string $form, array $f, array $opt = []): array
    {
        self::ensure();
        $ip = self::ip(); $cc = self::country();
        $email = strtolower(trim((string) ($f['email'] ?? '')));
        $text = (string) ($f['text'] ?? '');
        $hash = trim($text) !== '' ? hash('sha256', mb_strtolower(preg_replace('/\s+/u', ' ', trim($text)))) : '';
        $reasons = []; $score = 0; $verdict = 'pass';

        if (trim((string) ($f['hp'] ?? '')) !== '') { $verdict = 'blocked'; $reasons[] = 'honeypot'; }
        if ($verdict === 'pass' && ($b = self::blockedBy($f))) { $verdict = 'blocked'; $reasons[] = 'block list: ' . $b['kind'] . ' ' . $b['value']; }
        /* A link in a name (or another one-line field the form names in 'short': location,
           subject) is a bot: people never put one there. The 2026-12 contact-form wave
           ("New note from @sofi_chic: https://share.google/…" in name, location and subject). */
        if ($verdict === 'pass' && ($why = self::linkInShort($f))) { $verdict = 'blocked'; $reasons[] = $why; }

        if ($verdict === 'pass') {
            $perIp = (int) ($opt['per_ip_hour'] ?? 6);
            if ($ip !== '' && self::count('SELECT COUNT(*) FROM form_events WHERE ip = ? AND form = ? AND created_at >= ?', [$ip, $form, self::ago(3600)]) >= $perIp) { $verdict = 'limited'; $reasons[] = 'rate: ip per form'; }
            elseif ($ip !== '' && self::count('SELECT COUNT(*) FROM form_events WHERE ip = ? AND created_at >= ?', [$ip, self::ago(86400)]) >= (int) self::cfg('AV_FORMGUARD_IP_DAY', '40')) { $verdict = 'limited'; $reasons[] = 'rate: ip per day'; }
            elseif ($email !== '' && self::count('SELECT COUNT(*) FROM form_events WHERE email = ? AND form = ? AND created_at >= ?', [$email, $form, self::ago(86400)]) >= (int) ($opt['per_email_day'] ?? 4)) { $verdict = 'limited'; $reasons[] = 'rate: email per day'; }
        }

        if ($verdict === 'pass' && self::cfg('AV_TURNSTILE_SECRET') !== '') {
            $good = self::turnstileOk((string) ($f['turnstile'] ?? ''), $ip);
            if (!$good) {
                if (self::cfg('AV_FORMGUARD_TURNSTILE', 'score') === 'required') { $verdict = 'blocked'; $reasons[] = 'turnstile failed'; }
                else { $score += 4; $reasons[] = 'turnstile failed (+4)'; }
            }
        }

        if ($verdict === 'pass' && empty($opt['no_score'])) {
            $low = mb_strtolower($text);
            preg_match_all('~https?://|www\.~i', $text, $m); $links = count($m[0]);
            if ($links > 1) { $score += 2 * ($links - 1); $reasons[] = $links . ' links (+' . 2 * ($links - 1) . ')'; }
            foreach (self::SHORTENERS as $s) if (str_contains($low, $s . '/')) { $score += 3; $reasons[] = 'short link (+3)'; break; }
            $ph = 0; foreach (self::PHRASES as $p) if (str_contains($low, $p)) $ph++;
            if ($ph) { $score += 3 * $ph; $reasons[] = $ph . ' spam phrase(s) (+' . 3 * $ph . ')'; }
            if ($hash !== '') {
                $dup = self::count("SELECT COUNT(*) FROM form_events WHERE text_hash = ? AND created_at >= ? AND verdict <> 'limited'", [$hash, self::ago(7 * 86400)]);
                if ($dup >= 1) { $score += $dup >= 3 ? 9 : 4; $reasons[] = 'same text sent ' . $dup . ' time(s) before'; }
            }
            if (isset($f['ms']) && is_numeric($f['ms']) && (int) $f['ms'] > 0 && (int) $f['ms'] < 2500) { $score += 4; $reasons[] = 'filled in under 2.5 s (+4)'; }
            /* Browser proof (lib/BotShield.php, ADR 0040): every page fetches /shield.php, which sets
               av_pass. A script that posts straight at the form has neither it nor the av_ms timer. */
            if (self::fromWeb()) {
                $noPass = class_exists('BotShield') && !BotShield::passOk();
                $noMs = !isset($f['ms']) || !is_numeric($f['ms']) || (int) $f['ms'] <= 0;
                if ($noPass) { $score += 3; $reasons[] = 'no browser proof (+3)'; }
                if ($noMs) { $score += 2; $reasons[] = 'no page timer (+2)'; }
            }
            $dom = str_contains($email, '@') ? substr($email, strrpos($email, '@') + 1) : '';
            if ($dom !== '' && in_array($dom, self::DISPOSABLE, true)) { $score += 4; $reasons[] = 'disposable email (+4)'; }
            $letters = preg_match_all('/\p{L}/u', $text);
            if ($letters > 40 && preg_match_all('/\p{Lu}/u', $text) / max(1, $letters) > 0.6) { $score += 2; $reasons[] = 'mostly capitals (+2)'; }
            if ($score >= self::BLOCK_AT) $verdict = 'blocked';
            elseif ($score >= self::HOLD_AT) $verdict = 'held';
        }

        if (!empty($opt['never_drop']) && in_array($verdict, ['blocked'], true) && !in_array('honeypot', $reasons, true)) $verdict = 'held';

        $db = Database::pdo();
        $db->prepare('INSERT INTO form_events (form, verdict, score, reasons, ip, country, email, name, text_hash, summary, payload, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
           ->execute([mb_substr($form, 0, 40), $verdict, $score, mb_substr(implode('; ', $reasons), 0, 500), mb_substr($ip, 0, 64), $cc, mb_substr($email, 0, 254),
                      mb_substr((string) ($f['name'] ?? ''), 0, 120), $hash, mb_substr(trim(preg_replace('/\s+/u', ' ', $text)), 0, 400),
                      $verdict === 'held' ? json_encode($f['payload'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null, self::now()]);
        $id = (int) $db->lastInsertId();

        if ($verdict === 'blocked') self::autoBlock($ip, $email);
        if (mt_rand(1, 50) === 1) self::prune();

        return ['verdict' => $verdict, 'ok' => $verdict === 'pass', 'silent' => in_array($verdict, ['blocked', 'held'], true),
                'reasons' => $reasons, 'score' => $score, 'id' => $id,
                'message' => $verdict === 'limited' ? 'Too many tries from here. Please wait a while and try again.' : ''];
    }

    /** Why a one-line field (the name, and any in $f['short']) reads as a bot, or ''. */
    public static function linkInShort(array $f): string
    {
        $fields = array_merge(['name' => (string) ($f['name'] ?? '')], array_map('strval', (array) ($f['short'] ?? [])));
        foreach ($fields as $k => $v) {
            if ($v === '') continue;
            if (preg_match('~https?:|www\.|\b[a-z0-9-]+\.(?:com|net|org|info|biz|google|gle|ly|io|me|xyz|top|ru|cn|link|app|page|site|online|club|shop|click|cc|co|gl|gd|to)(?:/|\b)~i', $v)) return 'link in a one-line field (' . (is_int($k) ? 'short' : $k) . ')';
            if (preg_match('~(?:^|\s)@[a-z0-9_.]{3,}\s*:~i', $v)) return 'chat-bait handle in a one-line field (' . (is_int($k) ? 'short' : $k) . ')';
        }
        return '';
    }

    /** Tests set this; otherwise a request is "from the web" when a web server runs PHP. */
    public static ?bool $web = null;
    private static function fromWeb(): bool
    {
        return self::$web ?? (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg');
    }

    /** A line in the log without a form check (lib/BotShield.php's refusals). */
    public static function note(string $form, string $verdict, string $reason): void
    {
        self::ensure();
        Database::pdo()->prepare('INSERT INTO form_events (form, verdict, score, reasons, ip, country, email, name, text_hash, summary, payload, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([mb_substr($form, 0, 40), $verdict, 0, mb_substr($reason, 0, 500), mb_substr(self::ip(), 0, 64), self::country(), '', '', '', '', null, self::now()]);
    }

    /** 5 refusals in 24 h from one IP or email: blocked for 7 days. */
    private static function autoBlock(string $ip, string $email): void
    {
        foreach ([['ip', $ip], ['email', $email]] as [$kind, $val]) {
            if ($val === '') continue;
            $n = self::count("SELECT COUNT(*) FROM form_events WHERE $kind = ? AND verdict = 'blocked' AND created_at >= ?", [$val, self::ago(86400)]);
            if ($n < 5) continue;
            if (self::count('SELECT COUNT(*) FROM form_blocks WHERE kind = ? AND value = ? AND (expires_at = \'\' OR expires_at > ?)', [$kind, $val, self::now()]) > 0) continue;
            self::block($kind, $val, 'Automatic: refused ' . $n . ' times in 24 hours', 'system', gmdate('Y-m-d H:i:s', time() + 7 * 86400));
        }
    }

    public static function block(string $kind, string $value, string $note, string $by, string $expires = ''): array
    {
        self::ensure();
        $kind = strtolower(trim($kind)); $value = trim($value);
        if (!in_array($kind, self::KINDS, true)) return ['ok' => false, 'error' => 'Choose what to block: IP, email, domain, phone, name, phrase or country.'];
        if ($value === '' || mb_strlen($value) > 200) return ['ok' => false, 'error' => 'Type what to block.'];
        if ($kind === 'ip') {
            [$net, $bits] = array_pad(explode('/', $value, 2), 2, null);
            if (@inet_pton($net) === false || ($bits !== null && (!ctype_digit($bits) || (int) $bits > (str_contains($net, ':') ? 128 : 32)))) return ['ok' => false, 'error' => 'That is not an IP address or range (like 102.89.1.5 or 102.89.0.0/16).'];
            if ($bits !== null && (int) $bits < (str_contains($net, ':') ? 32 : 8)) return ['ok' => false, 'error' => 'That range is too wide: it would block a large part of the internet.'];
            if (self::ipMatches(self::ip(), $value) && $by !== 'system') return ['ok' => false, 'error' => 'That would block your own connection. Ask someone on another connection to add it.'];
        }
        if ($kind === 'email' && !filter_var($value, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'That is not an email address.'];
        if ($kind === 'country' && !preg_match('/^[A-Za-z]{2}$/', $value)) return ['ok' => false, 'error' => 'Use the two-letter country code, like NG or US.'];
        if ($kind === 'phrase' && mb_strlen($value) < 4) return ['ok' => false, 'error' => 'A phrase needs at least 4 characters, so it does not catch ordinary words.'];
        if ($expires !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', $expires)) return ['ok' => false, 'error' => 'Pick an end date, or leave it empty for no end.'];
        if (strlen($expires) === 10) $expires .= ' 23:59:59';
        Database::pdo()->prepare('INSERT INTO form_blocks (kind, value, note, expires_at, created_by, created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$kind, $kind === 'country' ? strtoupper($value) : $value, mb_substr($note, 0, 300), $expires, mb_substr($by, 0, 160), self::now()]);
        $id = (int) Database::pdo()->lastInsertId();
        if (class_exists('AdminAudit') && $by !== 'system') AdminAudit::log('formguard', 'block', $kind . ':' . $value, $note, null, $by);
        return ['ok' => true, 'id' => $id];
    }

    public static function unblock(int $id, string $by): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM form_blocks WHERE id = ?'); $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return ['ok' => false, 'error' => 'That block is gone.'];
        Database::pdo()->prepare('DELETE FROM form_blocks WHERE id = ?')->execute([$id]);
        if (class_exists('AdminAudit')) AdminAudit::log('formguard', 'unblock', $r['kind'] . ':' . $r['value'], '', null, $by);
        return ['ok' => true];
    }

    public static function blocks(): array
    {
        self::ensure();
        return Database::pdo()->query("SELECT * FROM form_blocks ORDER BY (expires_at = '') DESC, id DESC LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Recent decisions; $verdict '' for all. Payloads only for held rows. */
    public static function events(string $verdict = '', int $limit = 100): array
    {
        self::ensure();
        $limit = max(1, min(500, $limit));
        $st = $verdict !== '' ? Database::pdo()->prepare("SELECT * FROM form_events WHERE verdict = ? AND released_at = '' ORDER BY id DESC LIMIT $limit")
                              : Database::pdo()->prepare("SELECT * FROM form_events ORDER BY id DESC LIMIT $limit");
        $st->execute($verdict !== '' ? [$verdict] : []);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function stats(int $days = 7): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT form, verdict, COUNT(*) AS n FROM form_events WHERE created_at >= ? GROUP BY form, verdict');
        $st->execute([self::ago($days * 86400)]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['form']][$r['verdict']] = (int) $r['n'];
        $top = Database::pdo()->prepare("SELECT ip, country, COUNT(*) AS n FROM form_events WHERE verdict IN ('blocked','held','limited') AND created_at >= ? AND ip <> '' GROUP BY ip, country ORDER BY n DESC LIMIT 10");
        $top->execute([self::ago($days * 86400)]);
        return ['by_form' => $out, 'top_ips' => $top->fetchAll(PDO::FETCH_ASSOC)];
    }

    /**
     * Release a held submission: it is emailed to the staff address with everything the sender
     * wrote, so a person can answer it. The form itself is not run again.
     */
    public static function release(int $id, string $by): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM form_events WHERE id = ? AND verdict = 'held' AND released_at = ''"); $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return ['ok' => false, 'error' => 'Nothing held with that number.'];
        $p = json_decode((string) $r['payload'], true) ?: [];
        $rows = [];
        foreach ($p as $k => $v) if (is_scalar($v) && (string) $v !== '') $rows[] = '<b>' . htmlspecialchars((string) $k, ENT_QUOTES, 'UTF-8') . ':</b> ' . nl2br(htmlspecialchars(mb_substr((string) $v, 0, 4000), ENT_QUOTES, 'UTF-8'));
        $to = defined('ADMIN_EMAIL') && ADMIN_EMAIL ? (string) ADMIN_EMAIL : 'cacentre@afrovanguard.org.ng';
        $ok = class_exists('Mailer') && Mailer::send($to, 'Released from the spam hold: ' . $r['form'] . ' form', Mailer::shell('A form submission released by ' . $by, $rows ?: ['(No fields were kept.)']), ['replyTo' => (string) $r['email']]);
        Database::pdo()->prepare('UPDATE form_events SET released_at = ?, released_by = ? WHERE id = ?')->execute([self::now(), mb_substr($by, 0, 160), $id]);
        if (class_exists('AdminAudit')) AdminAudit::log('formguard', 'release', '#' . $id, $r['form'] . ' from ' . $r['email'], null, $by);
        return ['ok' => true, 'mailed' => (bool) $ok, 'to' => $to];
    }

    /** Throw away a held submission (and optionally block its sender). */
    public static function discard(int $id, string $by, string $blockKind = ''): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM form_events WHERE id = ?'); $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return ['ok' => false, 'error' => 'Nothing with that number.'];
        Database::pdo()->prepare("UPDATE form_events SET payload = NULL, released_at = ?, released_by = ?, verdict = CASE WHEN verdict = 'held' THEN 'discarded' ELSE verdict END WHERE id = ?")
            ->execute([self::now(), mb_substr('discarded by ' . $by, 0, 160), $id]);
        $blocked = null;
        if (in_array($blockKind, ['ip', 'email', 'domain'], true)) {
            $val = $blockKind === 'ip' ? (string) $r['ip'] : ($blockKind === 'email' ? (string) $r['email'] : substr((string) $r['email'], strrpos((string) $r['email'], '@') + 1));
            if ($val !== '') $blocked = self::block($blockKind, $val, 'From held submission #' . $id . ' (' . $r['form'] . ')', $by);
        }
        return ['ok' => true, 'blocked' => $blocked];
    }

    /** Decisions older than KEEP_DAYS go, with their IPs. Blocks that ended a month ago go. */
    public static function prune(): void
    {
        self::ensure();
        Database::pdo()->prepare('DELETE FROM form_events WHERE created_at < ?')->execute([self::ago(self::KEEP_DAYS * 86400)]);
        Database::pdo()->prepare("DELETE FROM form_blocks WHERE expires_at <> '' AND expires_at < ?")->execute([self::ago(30 * 86400)]);
    }

    /** The public half of Turnstile for the browser (assets/site/avshield.js). */
    public static function publicConfig(): array
    {
        return ['turnstile' => self::cfg('AV_TURNSTILE_SITEKEY')];
    }
}
