<?php
/**
 * lib/WhatsAppWebhook.php — what Meta tells us about our WhatsApp messages, when the
 * site talks to Meta's Cloud API directly instead of through Kapso (ADR 0170).
 *
 * Meta accepts a message at once and reports its fate later (sent, delivered, read,
 * failed with a code) by calling integrations/whatsapp.php. Kapso used to keep that
 * history for us; going direct, we keep it ourselves, so the Studio's three checks
 * (one message's delivery, recent failures, this month's use) keep working.
 *
 *   verify()   Meta's one-time GET handshake: hub.verify_token must equal AV_META_VERIFY_TOKEN.
 *   receive()  each POST, signed X-Hub-Signature-256 = HMAC-SHA256(body, AV_META_APP_SECRET).
 *              Refused unsigned, wrongly signed, or with no app secret set. Only events for
 *              our own phone number ID are kept.
 *
 * Numbers are kept masked (+234 ••• ••• 1234), never whole: enough to see a pattern,
 * not to read a member's line. Kept 120 days.
 */
declare(strict_types=1);

final class WhatsAppWebhook
{
    public const KEEP_DAYS = 120;

    public static function ensure(): void
    {
        static $done = false;
        if ($done) return;
        Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS wa_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            wamid VARCHAR(160) NOT NULL DEFAULT '',
            direction VARCHAR(8) NOT NULL DEFAULT '',
            status VARCHAR(16) NOT NULL DEFAULT '',
            code VARCHAR(16) NOT NULL DEFAULT '',
            reason VARCHAR(300) NOT NULL DEFAULT '',
            who VARCHAR(32) NOT NULL DEFAULT '',
            kind VARCHAR(40) NOT NULL DEFAULT '',
            at INTEGER NOT NULL DEFAULT 0
        );
        CREATE INDEX IF NOT EXISTS ix_wa_events_wamid ON wa_events(wamid);
        CREATE INDEX IF NOT EXISTS ix_wa_events_at ON wa_events(at);");
        $done = true;
    }

    private static function cfg(string $k): string
    {
        $v = getenv($k);
        if ($v === false || $v === '') $v = defined($k) ? (string) constant($k) : '';
        return trim((string) $v);
    }

    /* ── Meta's calls ─────────────────────────────────────────────────── */

    /** The subscription handshake. @return array{0:int, 1:string} HTTP status and body. */
    public static function verify(array $q): array
    {
        $want = self::cfg('AV_META_VERIFY_TOKEN');
        $mode = (string) ($q['hub_mode'] ?? $q['hub.mode'] ?? '');
        $tok = (string) ($q['hub_verify_token'] ?? $q['hub.verify_token'] ?? '');
        $challenge = (string) ($q['hub_challenge'] ?? $q['hub.challenge'] ?? '');
        if ($want === '' || $mode !== 'subscribe' || !hash_equals($want, $tok) || !preg_match('/^[A-Za-z0-9_\-]{1,200}$/', $challenge)) return [403, 'Refused.'];
        return [200, $challenge];
    }

    /** One POST from Meta. @return array{0:int, 1:string, 2:int} HTTP status, body, events kept. */
    public static function receive(string $raw, string $signature): array
    {
        $secret = self::cfg('AV_META_APP_SECRET');
        if ($secret === '') return [503, 'The app secret is not set.', 0];
        $sig = str_starts_with($signature, 'sha256=') ? substr($signature, 7) : '';
        if ($sig === '' || !hash_equals(hash_hmac('sha256', $raw, $secret), strtolower($sig))) return [403, 'Bad signature.', 0];
        $j = json_decode($raw, true);
        if (!is_array($j)) return [400, 'Not JSON.', 0];
        self::ensure();
        $mine = self::cfg('AV_KAPSO_PHONE_NUMBER_ID');
        $ins = Database::pdo()->prepare('INSERT INTO wa_events (wamid, direction, status, code, reason, who, kind, at) VALUES (?,?,?,?,?,?,?,?)');
        $n = 0;
        foreach ((array) ($j['entry'] ?? []) as $e) {
            foreach ((array) ($e['changes'] ?? []) as $c) {
                $v = is_array($c['value'] ?? null) ? $c['value'] : [];
                if ($mine === '' || (string) ($v['metadata']['phone_number_id'] ?? '') !== $mine) continue;   /* another number's news is not ours */
                foreach ((array) ($v['statuses'] ?? []) as $s) {
                    if (!is_array($s)) continue;
                    $err = is_array($s['errors'][0] ?? null) ? $s['errors'][0] : [];
                    $why = trim((string) ($err['title'] ?? '') . ((string) ($err['error_data']['details'] ?? $err['message'] ?? '') !== '' ? ': ' . (string) ($err['error_data']['details'] ?? $err['message']) : ''), ': ');
                    $ins->execute([mb_substr((string) ($s['id'] ?? ''), 0, 160), 'out', mb_substr(strtolower((string) ($s['status'] ?? '')), 0, 16),
                        mb_substr((string) ($err['code'] ?? ''), 0, 16), mb_substr($why, 0, 300), EngageChannels::maskPhone((string) ($s['recipient_id'] ?? '')),
                        mb_substr((string) ($s['pricing']['category'] ?? ''), 0, 40), self::ts($s['timestamp'] ?? '')]);
                    $n++;
                }
                foreach ((array) ($v['messages'] ?? []) as $m) {
                    if (!is_array($m)) continue;
                    $ins->execute([mb_substr((string) ($m['id'] ?? ''), 0, 160), 'in', 'received', '', '', EngageChannels::maskPhone((string) ($m['from'] ?? '')),
                        mb_substr((string) ($m['type'] ?? ''), 0, 40), self::ts($m['timestamp'] ?? '')]);
                    $n++;
                }
            }
        }
        if ($n && random_int(1, 50) === 1) self::prune();
        return [200, 'OK', $n];
    }

    private static function ts($t): int
    {
        $t = (string) $t;
        return ctype_digit($t) ? (int) $t : time();
    }

    public static function prune(): void
    {
        self::ensure();
        Database::pdo()->prepare('DELETE FROM wa_events WHERE at < ?')->execute([time() - self::KEEP_DAYS * 86400]);
    }

    /* ── What the Studio reads (same shapes as the Kapso readers) ─────── */

    public static function delivery(string $wamid): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM wa_events WHERE wamid = ? AND direction = 'out' ORDER BY at DESC, id DESC LIMIT 1");
        $st->execute([$wamid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return ['ok' => false, 'error' => 'Meta has not reported on that message yet. Wait a few seconds and check again (and check the webhook is subscribed).'];
        return ['ok' => true, 'status' => (string) $r['status'], 'code' => (string) $r['code'], 'reason' => (string) $r['reason'],
                'meaning' => EngageChannels::waCodeMeaning((string) $r['code']), 'to' => (string) $r['who'], 'at' => gmdate('Y-m-d H:i', (int) $r['at']) . ' UTC', 'error' => ''];
    }

    public static function failures(int $limit = 20): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM wa_events WHERE direction = 'out' AND status = 'failed' ORDER BY at DESC, id DESC LIMIT " . max(1, min(100, $limit)));
        $st->execute();
        $items = array_map(static fn($r) => ['status' => 'failed', 'code' => (string) $r['code'], 'reason' => (string) $r['reason'],
            'meaning' => EngageChannels::waCodeMeaning((string) $r['code']), 'to' => (string) $r['who'], 'at' => gmdate('Y-m-d H:i', (int) $r['at']) . ' UTC'], $st->fetchAll(PDO::FETCH_ASSOC));
        return ['ok' => true, 'items' => $items, 'error' => ''];
    }

    /** This month: each outbound message once, at its latest status; each inbound one once. */
    public static function usage(): array
    {
        self::ensure();
        $since = strtotime(gmdate('Y-m-01') . ' 00:00:00 UTC');
        $st = Database::pdo()->prepare('SELECT wamid, direction, status, who, kind, at FROM wa_events WHERE at >= ? ORDER BY at, id LIMIT 50000');
        $st->execute([$since]);
        $msgs = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = $r['direction'] . '|' . ($r['wamid'] !== '' ? $r['wamid'] : uniqid('', true));
            $prev = $msgs[$k] ?? null;
            $msgs[$k] = ['direction' => $r['direction'] === 'in' ? 'inbound' : 'outbound', 'status' => (string) $r['status'], 'who' => (string) $r['who'],
                         'kind' => (string) ($r['kind'] !== '' ? $r['kind'] : ($prev['kind'] ?? '')), 'day' => $prev['day'] ?? gmdate('Y-m-d', (int) $r['at'])];
        }
        $out = ['ok' => true, 'error' => '', 'since' => gmdate('Y-m-01'), 'total' => count($msgs), 'complete' => true,
                'direction' => [], 'status' => [], 'kind' => [], 'day' => [], 'top_to' => []];
        $inc = static function (array &$a, string $k): void { $k = $k === '' ? 'unknown' : $k; $a[$k] = ($a[$k] ?? 0) + 1; };
        foreach ($msgs as $m) {
            $inc($out['direction'], $m['direction']); $inc($out['status'], $m['status']); $inc($out['kind'], $m['kind']); $inc($out['day'], $m['day']);
            if ($m['who'] !== '') $inc($out['top_to'], $m['who'] . ($m['direction'] === 'inbound' ? ' (wrote in)' : ''));
        }
        arsort($out['direction']); arsort($out['status']); arsort($out['kind']); ksort($out['day']); arsort($out['top_to']);
        $out['top_to'] = array_slice($out['top_to'], 0, 10, true);
        return $out;
    }
}
