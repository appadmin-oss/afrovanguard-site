<?php
/**
 * lib/EngageWorker.php — the site's side of the Cloudflare Worker (workers/engage-relay).
 *
 * With AV_ENGAGE_DELIVERY = worker, Engage::deliver() checks every limit (EngageGuard) and then
 * QUEUES SMS and WhatsApp sends (engage_sends.code = 'queued', the provider-ready text in payload)
 * instead of calling Termii, Africa's Talking or Kapso itself. The Worker:
 *   pull    takes up to 50 queued sends; each is leased for 5 minutes (code 'leased'), so two
 *           pulls never get the same row and a crashed Worker's rows go back in the queue;
 *   report  gives back each result, written exactly as the site's own sends are (Engage::logResult:
 *           retries, the 429 pause, the failure webhook).
 *
 * Every call is signed: X-AV-Timestamp and X-AV-Signature = hex HMAC-SHA256(AV_WORKER_SECRET,
 * timestamp + "." + raw body), refused when more than 300 s off. No secret set: the endpoint is off.
 */
declare(strict_types=1);

final class EngageWorker
{
    public const LEASE = 300;
    public const TOLERANCE = 300;
    public const BATCH = 50;

    public static function secret(): string
    {
        $v = getenv('AV_WORKER_SECRET');
        if ($v === false || $v === '') $v = defined('AV_WORKER_SECRET') ? (string) constant('AV_WORKER_SECRET') : '';
        return trim((string) $v);
    }

    public static function sign(string $secret, string $ts, string $body): string { return hash_hmac('sha256', $ts . '.' . $body, $secret); }

    /** null when the call is genuine, else why not. */
    public static function refuse(string $ts, string $sig, string $body): ?string
    {
        $secret = self::secret();
        if (strlen($secret) < 32) return 'The Worker is not set up: AV_WORKER_SECRET needs at least 32 characters.';
        if (!ctype_digit($ts) || abs(Engage::nowTs() - (int) $ts) > self::TOLERANCE) return 'Stale or missing timestamp.';
        if (!hash_equals(self::sign($secret, $ts, $body), strtolower($sig))) return 'Bad signature.';
        return null;
    }

    /** Lease up to $max queued sends. */
    public static function pull(int $max = self::BATCH): array
    {
        Engage::ensure();
        $db = Database::pdo();
        $now = Engage::stamp();
        $max = max(1, min(self::BATCH, $max));
        $st = $db->prepare("SELECT id, channel, payload FROM engage_sends WHERE ok = 0 AND channel IN ('sms','whatsapp') AND (code = 'queued' OR (code = 'leased' AND retry_at <> '' AND retry_at <= ?)) ORDER BY id LIMIT $max");
        $st->execute([$now]);
        $jobs = [];
        $until = gmdate('Y-m-d H:i:s', Engage::nowTs() + self::LEASE);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            /* Claimed only if still unclaimed: a second pull at the same moment gets nothing for this row. */
            $up = $db->prepare("UPDATE engage_sends SET code = 'leased', retry_at = ? WHERE id = ? AND ok = 0 AND (code = 'queued' OR (code = 'leased' AND retry_at <= ?))");
            $up->execute([$until, (int) $r['id'], $now]);
            if ($up->rowCount() !== 1) continue;
            $p = json_decode((string) $r['payload'], true) ?: [];
            if (($p['to'] ?? '') === '') { [$k, $ref, $uid, $ch] = self::key((int) $r['id']); Engage::logResult($k, $ref, $uid, $ch, ['ok' => false, 'provider' => '', 'error' => 'No usable phone number.', 'code' => ''], 1); continue; }
            $jobs[] = ['id' => (int) $r['id'], 'channel' => (string) $r['channel'], 'to' => (string) $p['to'], 'title' => (string) ($p['title'] ?? ''), 'text' => (string) ($p['text'] ?? '')];
        }
        return $jobs;
    }

    /** [kind, ref, uid, channel] of a send row, for Engage::logResult (attempts is passed separately). */
    private static function key(int $id): array
    {
        $st = Database::pdo()->prepare('SELECT kind, ref, user_id, channel FROM engage_sends WHERE id = ?'); $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? [(string) $r['kind'], (string) $r['ref'], (int) $r['user_id'], (string) $r['channel']] : ['', '', 0, ''];
    }

    /** Write the Worker's results. Only rows it holds a lease on are changed. */
    public static function report(array $results): array
    {
        Engage::ensure();
        $done = 0;
        foreach (array_slice($results, 0, self::BATCH * 2) as $res) {
            $id = (int) ($res['id'] ?? 0);
            $st = Database::pdo()->prepare("SELECT kind, ref, user_id, channel, attempts FROM engage_sends WHERE id = ? AND code = 'leased' AND ok = 0"); $st->execute([$id]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) continue;
            Engage::logResult((string) $r['kind'], (string) $r['ref'], (int) $r['user_id'], (string) $r['channel'], [
                'ok' => !empty($res['ok']), 'provider' => mb_substr((string) ($res['provider'] ?? ''), 0, 20),
                'error' => mb_substr((string) ($res['error'] ?? ''), 0, 300), 'code' => mb_substr((string) ($res['code'] ?? ''), 0, 16),
            ], max(1, (int) $r['attempts']));
            $done++;
        }
        return ['ok' => true, 'written' => $done];
    }
}
