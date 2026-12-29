<?php
/**
 * One place to check any document the Afrovanguard family issues
 * (verify.afrovanguard.org.ng, ADR 0038).
 *
 * A code is read by its prefix and answered by whoever issued it:
 *
 *   here       AV-  AVP-  (Academy course and programme certificates)
 *              AVC-       (quarterly commitment certificates)
 *              AVR-       (volunteer reference letters)
 *              AVD-       (the document register: letters and papers from any issuer)
 *              AVQR-      (member cards)
 *              NGV-…<id>  NGVR-…<id>  (NGV certificates and receipts; the id rides after a dot)
 *   NextGen    NGG-…<check>, NGGV-, NGGS-, MEMQR-  (signed lookup, purpose "verify.")
 *   CACENTRE   CAC-…<id>, PS-…<id>.<month>                         (the AV_SSO_SECRET bridge, door "verify")
 *
 * What comes back is the same shape whoever answered, and only what a person
 * shown the document needs: what it is, who holds it, when it was issued and
 * whether it still stands. A revoked document says so; a wrong check code says
 * "not found", never "exists, wrong code".
 *
 * Old links (academy/verify.php, certificates/*.php, academy/ngv/*.php) keep
 * working. New ones are built with VerifyHub::url().
 */
declare(strict_types=1);

final class VerifyHub
{
    public const DEFAULT_URL = 'https://verify.afrovanguard.org.ng';
    public const REGISTER_RE = '/^AVD-[0-9A-F]{12}$/';
    public const ISSUERS = ['afrovanguard' => 'Afrovanguard', 'cacentre' => 'CACENTRE', 'ngv' => 'NGV (Next Generation Vanguard)', 'ngg' => 'NextGen Genius'];
    public const KINDS = ['letter' => 'Letter', 'certificate' => 'Certificate', 'attestation' => 'Attestation', 'other' => 'Document'];

    /** Swapped in tests: fn(string $url, string $body, array $headers): ['code' => int, 'body' => string]. */
    public static $transport = null;
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        require_once AV_ROOT . '/lib/Migrations.php';
        Migrations::runSql(Database::pdo(), AV_ROOT . '/db/migrations/0024_verify_register.main.sql');
    }

    /* ── Addresses ──────────────────────────────────────────────────────── */

    public static function base(): string
    {
        $v = self::setting('VERIFY_URL');
        return rtrim($v !== '' ? $v : self::DEFAULT_URL, '/');
    }

    /** The address printed on a document: https://verify.afrovanguard.org.ng/<CODE>[.<extra>]. */
    public static function url(string $code, string $extra = ''): string
    {
        $code = strtoupper(trim($code));
        $extra = trim($extra);
        return self::base() . '/' . rawurlencode($code) . ($extra !== '' ? '.' . rawurlencode($extra) : '');
    }

    /* ── Reading what somebody typed, pasted or scanned ─────────────────── */

    /**
     * ['code' => 'AVR-…', 'extra' => '…'] from a bare code, a hub address, or
     * any of the older verify links. Never trusts the host of a pasted URL for
     * anything but telling which old link shape it is.
     */
    public static function parse(string $raw): array
    {
        $raw = trim(mb_substr($raw, 0, 400));
        if ($raw === '') return ['code' => '', 'extra' => ''];
        if (preg_match('~^https?://~i', $raw) || str_starts_with($raw, '/')) {
            $u = parse_url($raw) ?: [];
            $path = rawurldecode((string) ($u['path'] ?? ''));
            parse_str((string) ($u['query'] ?? ''), $q);
            $q = array_map(static fn($v) => is_string($v) ? $v : '', $q);
            if (preg_match('~/academy/verify\.php$~', $path) || preg_match('~/certificates/(commitment|reference)\.php$~', $path))
                return self::split((string) ($q['serial'] ?? $q['id'] ?? ''));
            if (preg_match('~/academy/ngv/certificate\.php$~', $path)) return ['code' => strtoupper((string) ($q['c'] ?? '')), 'extra' => (string) (int) ($q['id'] ?? 0)];
            if (preg_match('~/academy/ngv/receipt\.php$~', $path))     return ['code' => strtoupper((string) ($q['c'] ?? '')), 'extra' => (string) (int) ($q['id'] ?? 0)];
            if (preg_match('~/staff/certificate\.php$~', $path))       return ['code' => strtoupper((string) ($q['c'] ?? '')), 'extra' => (string) (int) ($q['id'] ?? 0)];
            if (preg_match('~/staff/payslip\.php$~', $path))           return ['code' => strtoupper((string) ($q['c'] ?? '')), 'extra' => (int) ($q['id'] ?? 0) . '.' . (string) ($q['p'] ?? '')];
            if (preg_match('~/verify/(NGG-[A-Z0-9-]+)$~i', $path, $m)) return ['code' => strtoupper($m[1]), 'extra' => (string) ($q['c'] ?? '')];
            if (preg_match('~/cert/([A-Z0-9-]+)$~i', $path, $m))       return ['code' => strtoupper($m[1]), 'extra' => ''];
            if (isset($q['code']) && $q['code'] !== '')                return self::split((string) $q['code']);
            $last = (string) basename($path);
            return self::split($last);
        }
        return self::split($raw);
    }

    /** "CODE.extra" → parts. The code is upper-cased; the extra keeps its case (a month is 2026-05). */
    private static function split(string $s): array
    {
        $s = trim($s);
        $s = (string) preg_replace('/\s+/', '', $s);
        $dot = strpos($s, '.');
        $code = $dot === false ? $s : substr($s, 0, $dot);
        $extra = $dot === false ? '' : substr($s, $dot + 1);
        return ['code' => strtoupper($code), 'extra' => $extra];
    }

    /** Who answers for a code: 'local', 'ngg', 'cacentre' or ''. */
    public static function issuerOf(string $code): string
    {
        $code = strtoupper($code);
        if (preg_match('/^(AV|AVP)-[0-9A-F]{12}-\d{4}$/', $code)) return 'local';
        if (preg_match('/^AVC-[0-9A-F]{10}-\d{4}Q[1-4]$/', $code)) return 'local';
        if (preg_match('/^AVR-[0-9A-F]{10}$/', $code)) return 'local';
        if (preg_match(self::REGISTER_RE, $code)) return 'local';
        if (preg_match('/^AVQR-[0-9A-Z]{12,24}$/', $code)) return 'local';
        if (preg_match('/^NGVR?-[0-9A-F]{10}$/', $code)) return 'local';
        if (preg_match('/^NGG-[A-Z0-9-]{6,32}$/', $code)) return 'ngg';
        if (preg_match('/^NGG[VS]-[0-9A-F]{10}$/', $code)) return 'ngg';
        if (preg_match('/^MEMQR-[0-9A-Z]{8,32}$/', $code)) return 'ngg';   /* SUMQR/VOLQR are short gate tokens, never public */
        if (preg_match('/^CAC-[0-9A-F]{10}$/', $code)) return 'cacentre';
        if (preg_match('/^PS-[0-9A-F]{10}$/', $code)) return 'cacentre';
        return '';
    }

    /* ── The check ──────────────────────────────────────────────────────── */

    /**
     * Check one code. Always the same keys:
     *   result     found | not_found | bad_code | unavailable | limited
     *   status     valid | revoked | void | superseded (when found)
     *   issuer, kind, holder, title, issued_on, revoked_on, facts [[label, value]], code, url
     */
    public static function check(string $raw, bool $rateLimit = true): array
    {
        $p = self::parse($raw);
        $code = $p['code']; $extra = $p['extra'];
        $who = self::issuerOf($code);
        $base = ['result' => 'bad_code', 'status' => '', 'issuer' => '', 'kind' => '', 'holder' => '', 'title' => '',
                 'issued_on' => '', 'revoked_on' => '', 'facts' => [], 'code' => $code, 'url' => ''];
        if ($code === '') return ['result' => 'empty'] + $base;
        if ($who === '') return $base;
        if ($rateLimit && !av_rate_ok('verify_hub', 60, 600)) return ['result' => 'limited'] + $base;
        $base['url'] = self::url($code, $extra);
        try {
            $r = $who === 'local' ? self::local($code, $extra) : self::remote($who, $code, $extra);
        } catch (Throwable $e) {
            error_log('[verify] ' . $code . ': ' . $e->getMessage());
            $r = ['result' => 'unavailable'];
        }
        if ($r === null) return ['result' => 'not_found'] + $base;
        return array_merge($base, $r);
    }

    private static function found(string $status, string $issuer, string $kind, string $holder, string $title, string $issued, string $revoked = '', array $facts = []): array
    {
        return ['result' => 'found', 'status' => $status, 'issuer' => $issuer, 'kind' => $kind, 'holder' => $holder, 'title' => $title,
                'issued_on' => self::day($issued), 'revoked_on' => $status === 'valid' ? '' : self::day($revoked), 'facts' => $facts];
    }

    private static function day(string $s): string
    {
        $s = trim($s);
        if ($s === '') return '';
        $t = strtotime($s);
        return $t ? gmdate('Y-m-d', $t) : '';
    }

    /** Documents this site issued. Null: no such document (or the check code is wrong). */
    private static function local(string $code, string $extra): ?array
    {
        if (preg_match('/^AVP-/', $code)) {
            $c = (new LmsCourseware())->programmeCertBySerial($code);
            if (!$c) return null;
            return self::found(CertRegister::isRevoked($c) ? 'revoked' : 'valid', 'Afrovanguard Academy', 'Programme certificate',
                (string) $c['learner'], (string) $c['programme_title'], (string) $c['issued_at'], (string) ($c['revoked_at'] ?? ''));
        }
        if (preg_match('/^AV-/', $code)) {
            $c = (new LmsRepository())->certificateBySerial($code);
            if (!$c) return null;
            $name = trim((string) ($c['printed_name'] ?? '')) !== '' ? (string) $c['printed_name'] : (string) $c['learner'];
            return self::found(CertRegister::isRevoked($c) ? 'revoked' : 'valid', 'Afrovanguard Academy', 'Course certificate',
                $name, (string) $c['course'], (string) $c['issued_at'], (string) ($c['revoked_at'] ?? ''));
        }
        if (preg_match('/^AVC-/', $code)) {
            $c = MeetingDiary::certificate($code);
            if (!$c) return null;
            return self::found((string) $c['status'] === 'valid' ? 'valid' : 'revoked', 'Afrovanguard', 'Commitment certificate',
                (string) $c['name'], 'Quarterly commitment, ' . str_replace('-', ' ', (string) $c['quarter']), (string) $c['issued_at'], (string) ($c['revoked_at'] ?? ''),
                [['Commitment', (int) $c['commitment_pct'] . '%'], ['CPI', (int) $c['cpi'] . ' of 1,000 (' . ucfirst(MeetingDiary::tier((int) $c['cpi'])) . ')']]);
        }
        if (preg_match('/^AVR-/', $code)) {
            $c = ReferenceLetters::verify($code);
            if (!$c) return null;
            return self::found($c['valid'] ? 'valid' : 'revoked', 'Afrovanguard', 'Volunteer reference letter',
                (string) $c['name'], 'Reference addressed to ' . (string) $c['addressed_to'], (string) $c['issued_on'], (string) $c['revoked_on']);
        }
        if (preg_match(self::REGISTER_RE, $code)) {
            $d = self::registered($code);
            if (!$d) return null;
            return self::found($d['status'] === 'valid' ? 'valid' : 'revoked', self::ISSUERS[$d['issuer']] ?? 'Afrovanguard',
                self::KINDS[$d['kind']] ?? 'Document', (string) $d['holder'], (string) $d['title'], (string) $d['issued_on'], (string) $d['revoked_at'],
                $d['reference'] !== '' ? [['Reference', (string) $d['reference']]] : []);
        }
        if (preg_match('/^AVQR-/', $code)) {
            $c = MemberCards::lookup($code);
            if (!$c) return null;
            $st = Database::pdo()->prepare('SELECT name, created_at FROM lms_users WHERE id = ?');
            $st->execute([(int) $c['member_id']]);
            $u = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            return self::found($c['void'] ? 'void' : 'valid', 'Afrovanguard', 'Member card', self::shortName((string) ($u['name'] ?? '')), 'Afrovanguard membership', '', '');
        }
        if (preg_match('/^NGVR-/', $code)) {
            $r = NgvLedger::receiptForVerify((int) $extra, $code);
            if (!$r) return null;
            return self::found($r['void'] ? 'void' : 'valid', 'NGV (Next Generation Vanguard)', 'Receipt', (string) $r['name'],
                (string) $r['lineLabel'] . ($r['period'] !== '' ? ', ' . $r['period'] : ''), (string) $r['paidOn'], '',
                [['Receipt', (string) $r['no']], ['Amount', '₦' . number_format((int) $r['amount'])]]);
        }
        if (preg_match('/^NGV-/', $code)) {
            $c = NgvMember::certForVerify((int) $extra, $code);
            if (!$c) return null;
            return self::found($c['revoked'] ? 'revoked' : 'valid', 'NGV (Next Generation Vanguard)', 'Certificate', (string) $c['name'],
                (string) $c['cert']['title'], (string) ($c['cert']['issued_on'] ?: $c['cert']['created_at'] ?? ''), (string) ($c['cert']['revoked_at'] ?? ''),
                trim((string) $c['cert']['issued_by']) !== '' ? [['Issued by', (string) $c['cert']['issued_by']]] : []);
        }
        return null;
    }

    /** "Ada Okafor" → "Ada O." — a card shows who holds it without their whole name. */
    public static function shortName(string $n): string
    {
        $parts = preg_split('/\s+/u', trim($n)) ?: [];
        if (!$parts || $parts[0] === '') return '';
        return count($parts) > 1 ? $parts[0] . ' ' . mb_substr((string) end($parts), 0, 1) . '.' : $parts[0];
    }

    /* ── The other sites ────────────────────────────────────────────────── */

    /**
     * Ask the site that issued the document, on the connection this site
     * already shares with it — no key of its own:
     *
     *   NextGen Genius  POST {NGG_URL}/api/hooks/verify.php, body {"op":"verify","code","extra"},
     *                   X-NGG-Timestamp + X-NGG-Signature: sha256=HMAC(NGG_WEBHOOK_SECRET, "verify." + ts + "." + body)
     *                   (the NGG shared secret, under a purpose of its own, as the volunteers and cards feeds are).
     *   CACENTRE        POST {CAC_SITE_URL}/api/verify.php, body {"token": CacSso::sign(...)}
     *                   — the v1 bridge token on AV_SSO_SECRET that every CACENTRE door uses (tasks,
     *                   leads, inventory, Wi-Fi), for its own door: {aud:"verify", typ:"verify.doc", code, extra}.
     *
     * Both answer {found:false} or {found:true, status, kind, holder, title, issued_on, revoked_on, facts}.
     */
    private static function remote(string $who, string $code, string $extra): ?array
    {
        $extra = mb_substr($extra, 0, 60);
        if ($who === 'ngg') {
            $secret = function_exists('av_ngg_secret') ? av_ngg_secret() : '';
            if ($secret === '') return ['result' => 'unavailable'];
            $url = NggVolunteers::baseUrl() . '/api/hooks/verify.php';
            $raw = (string) json_encode(['op' => 'verify', 'code' => $code, 'extra' => $extra], JSON_UNESCAPED_SLASHES);
            $ts = (string) time();
            $headers = ['Content-Type: application/json', 'Accept: application/json', 'X-NGG-Timestamp: ' . $ts,
                        'X-NGG-Signature: sha256=' . self::sign($secret, $ts, $raw)];
            $issuer = 'NextGen Genius';
        } else {
            if (!class_exists('CacSso') || !CacSso::ready()) return ['result' => 'unavailable'];
            $url = CacTasks::site() . '/api/verify.php';
            $raw = (string) json_encode(['token' => CacSso::sign(['aud' => 'verify', 'typ' => 'verify.doc', 'code' => $code, 'extra' => $extra])], JSON_UNESCAPED_SLASHES);
            $headers = ['Content-Type: application/json', 'Accept: application/json'];
            $issuer = 'CACENTRE';
        }
        if (is_callable(self::$transport)) {
            $r = (self::$transport)($url, $raw, $headers);
        } else {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $raw, CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4]);
            $out = curl_exec($ch);
            /* A fault on the CACENTRE bridge is told to the administrators, as on every other door. */
            if ($who === 'cacentre' && class_exists('CacBridge')) CacBridge::see($ch, $out, 'verify');
            $r = ['code' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'body' => is_string($out) ? $out : ''];
            curl_close($ch);
        }
        $j = json_decode((string) ($r['body'] ?? ''), true);
        if ((int) ($r['code'] ?? 0) !== 200 || !is_array($j)) return ['result' => 'unavailable'];
        if (empty($j['found'])) return null;
        $status = in_array($j['status'] ?? '', ['valid', 'revoked', 'void', 'superseded'], true) ? (string) $j['status'] : 'void';
        $facts = [];
        foreach (array_slice((array) ($j['facts'] ?? []), 0, 6) as $f) {
            if (is_array($f) && count($f) === 2) $facts[] = [mb_substr((string) $f[0], 0, 40), mb_substr((string) $f[1], 0, 120)];
        }
        $s = static fn($k, $n = 160) => mb_substr(trim((string) ($j[$k] ?? '')), 0, $n);
        return self::found($status, $issuer, $s('kind', 60) ?: 'Document', $s('holder', 120), $s('title'), $s('issued_on', 32), $s('revoked_on', 32), $facts);
    }

    public static function sign(string $secret, string $ts, string $raw): string
    {
        return hash_hmac('sha256', 'verify.' . $ts . '.' . $raw, $secret);
    }

    private static function setting(string $k): string
    {
        $v = getenv($k);
        if ($v === false || $v === '') $v = $_SERVER[$k] ?? ($_ENV[$k] ?? '');
        if (trim((string) $v) === '' && defined($k)) $v = (string) constant($k);
        if (trim((string) $v) === '' && class_exists('AvSettings')) { try { $v = (string) AvSettings::get($k); } catch (Throwable $e) {} }
        return trim((string) $v);
    }

    /* ── The register: letters and papers no system of ours generates ─────── */

    /** Anybody's own record is somebody else's to register or withdraw. */
    public static function own(string $holderEmail, string $actor): bool
    {
        $holderEmail = strtolower(trim($holderEmail));
        if ($holderEmail === '' || !preg_match_all('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $actor, $m)) return false;
        return in_array($holderEmail, array_map('strtolower', $m[0]), true);
    }

    private static function clean(string $s, int $max): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($s))), 0, $max);
    }

    /** Record a document so its code checks out. ['ok', 'serial', 'url'] or ['ok' => false, 'code', 'error']. */
    public static function register(array $in, string $actor): array
    {
        self::ensure();
        $issuer = (string) ($in['issuer'] ?? '');
        $kind = (string) ($in['kind'] ?? '');
        $title = self::clean((string) ($in['title'] ?? ''), 160);
        $holder = self::clean((string) ($in['holder'] ?? ''), 120);
        $email = strtolower(self::clean((string) ($in['holder_email'] ?? ''), 160));
        $issued = trim((string) ($in['issued_on'] ?? ''));
        if (!isset(self::ISSUERS[$issuer])) return ['ok' => false, 'code' => 'invalid', 'error' => 'Choose who issued it.'];
        if (!isset(self::KINDS[$kind])) return ['ok' => false, 'code' => 'invalid', 'error' => 'Choose what kind of document it is.'];
        if (mb_strlen($title) < 3) return ['ok' => false, 'code' => 'invalid', 'error' => 'Say what the document is, for example "Letter of internship placement".'];
        if (mb_strlen($holder) < 2) return ['ok' => false, 'code' => 'invalid', 'error' => 'Give the name the document is issued to.'];
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'code' => 'invalid', 'error' => 'That email address is not valid.'];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $issued) || strtotime($issued) === false || $issued > gmdate('Y-m-d', time() + 86400))
            return ['ok' => false, 'code' => 'invalid', 'error' => 'Give the date it was issued (not in the future).'];
        if (self::own($email, $actor) && !AdminRoles::alone($actor, 'documents', 'Registered a document issued to them: ' . $title, 'doc:new')) return ['ok' => false, 'code' => 'own_record', 'error' => 'Somebody else registers a document issued to you.'];
        $pdo = Database::pdo();
        for ($i = 0; $i < 5; $i++) {
            $serial = 'AVD-' . strtoupper(bin2hex(random_bytes(6)));
            try {
                $pdo->prepare('INSERT INTO verify_documents (serial, issuer, kind, title, holder, holder_email, reference, issued_on, signed_by, note, status, created_by, created_at)
                               VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$serial, $issuer, $kind, $title, $holder, $email, self::clean((string) ($in['reference'] ?? ''), 80), $issued,
                               self::clean((string) ($in['signed_by'] ?? ''), 120), self::clean((string) ($in['note'] ?? ''), 500), 'valid',
                               mb_substr($actor, 0, 191), gmdate('Y-m-d H:i:s')]);
                AdminAudit::log('documents', 'verify_register', 'doc:' . $serial, 'Registered ' . self::KINDS[$kind] . ' "' . $title . '" for ' . $holder . ' (' . self::ISSUERS[$issuer] . ')', null, $actor);
                return ['ok' => true, 'serial' => $serial, 'url' => self::url($serial)];
            } catch (PDOException $e) { if ($i === 4) throw $e; }
        }
        return ['ok' => false, 'code' => 'invalid', 'error' => 'Could not make a code. Try again.'];
    }

    /** Withdraw a registered document: it still answers, as revoked. Never deleted. */
    public static function withdraw(string $serial, string $reason, string $actor): array
    {
        self::ensure();
        $d = self::registered($serial);
        if (!$d) return ['ok' => false, 'code' => 'not_found', 'error' => 'No such document.'];
        if (self::own((string) $d['holder_email'], $actor) && !AdminRoles::alone($actor, 'documents', 'Withdrew a document issued to them', 'doc:' . $serial)) return ['ok' => false, 'code' => 'own_record', 'error' => 'Somebody else withdraws a document issued to you.'];
        if ($d['status'] !== 'valid') return ['ok' => false, 'code' => 'revoked', 'error' => 'That document is already withdrawn.'];
        $reason = self::clean($reason, 300);
        if (mb_strlen($reason) < 5) return ['ok' => false, 'code' => 'invalid', 'error' => 'Say why it is withdrawn.'];
        Database::pdo()->prepare("UPDATE verify_documents SET status = 'revoked', revoked_by = ?, revoked_at = ?, revoke_reason = ? WHERE serial = ? AND status = 'valid'")
            ->execute([mb_substr($actor, 0, 191), gmdate('Y-m-d H:i:s'), $reason, $d['serial']]);
        AdminAudit::log('documents', 'verify_withdraw', 'doc:' . $d['serial'], 'Withdrew "' . $d['title'] . '" for ' . $d['holder'] . ': ' . $reason, null, $actor);
        return ['ok' => true];
    }

    public static function registered(string $serial): ?array
    {
        self::ensure();
        $serial = strtoupper(trim($serial));
        if (!preg_match(self::REGISTER_RE, $serial)) return null;
        $st = Database::pdo()->prepare('SELECT * FROM verify_documents WHERE serial = ?');
        $st->execute([$serial]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** The register for the Studio, newest first; optionally filtered by text. */
    public static function registerList(string $q = '', int $limit = 200): array
    {
        self::ensure();
        $q = trim(str_replace(['%', '_', '\\'], '', $q));
        $sql = 'SELECT serial, issuer, kind, title, holder, holder_email, reference, issued_on, signed_by, status, created_by, created_at, revoked_at, revoke_reason FROM verify_documents';
        $args = [];
        if (mb_strlen($q) >= 2) { $sql .= ' WHERE LOWER(holder) LIKE ? OR LOWER(title) LIKE ? OR serial = ?'; $l = '%' . mb_strtolower($q) . '%'; $args = [$l, $l, strtoupper($q)]; }
        $st = Database::pdo()->prepare($sql . ' ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)));
        $st->execute($args);
        return array_map(static fn($r) => $r + ['url' => self::url((string) $r['serial'])], $st->fetchAll(PDO::FETCH_ASSOC));
    }
}
