<?php
/**
 * tests/webhooks.test.php — outbound webhooks that actually work, and safely.
 *
 *   • Signing: sha256=HMAC(timestamp + "." + body), the receiver's check refuses a
 *     changed body, a wrong secret and an old timestamp; the docs' PHP snippet agrees.
 *   • SSRF: only https, only public addresses — checked on save and again before
 *     each send (a name that later resolves to a private address is not sent to).
 *   • Delivery never happens inside Events::emit; the queue sends it, signed.
 *   • Retries back off exponentially with a cap; a row is sent by one sender only.
 *   • N failures in a row pause the endpoint, hold its queue and tell people, once;
 *     resuming re-queues what was held.
 *   • A test delivery is recorded and never counts toward the pause; a failed
 *     delivery can be retried; rotation signs with both secrets for a day.
 *   • The secret is never listed; every Studio change is audited.
 *
 * No network: Webhooks::$transport and Webhooks::$resolver stand in.
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

Webhooks::ensure();
$whDb = Database::pdo();
$whTag = bin2hex(random_bytes(3));
$whCalls = [];
$whCode = 200;
$whDns = ['hooks.example.org' => ['93.184.216.34'], 'rebind.example.org' => ['93.184.216.35'], 'mixed.example.org' => ['93.184.216.36', '10.1.2.3'], 'lan.example.org' => ['192.168.1.10']];
Webhooks::$resolver = static function (string $host) use (&$whDns): array { return $whDns[$host] ?? []; };
Webhooks::$transport = static function (string $url, array $headers, string $body, array $opt) use (&$whCalls, &$whCode): array {
    $h = [];
    foreach ($headers as $line) { [$k, $v] = array_map('trim', explode(':', $line, 2)); $h[strtolower($k)] = $v; }
    $whCalls[] = ['url' => $url, 'h' => $h, 'body' => $body, 'opt' => $opt];
    return ['code' => $whCode, 'body' => $whCode >= 300 ? 'upstream said no' : 'ok'];
};
$whTold = [];
Webhooks::$notifier = static function (array $ep, string $reason) use (&$whTold): void { $whTold[] = [(int) $ep['id'], $reason]; };
$whT = 1_900_000_000;
Webhooks::$now = $whT;
$whRow = static function (int $id) use ($whDb): array { $s = $whDb->prepare('SELECT * FROM webhook_deliveries WHERE id = ?'); $s->execute([$id]); return $s->fetch(PDO::FETCH_ASSOC) ?: []; };
$whEp = static function (int $id) use ($whDb): array { $s = $whDb->prepare('SELECT * FROM webhook_endpoints WHERE id = ?'); $s->execute([$id]); return $s->fetch(PDO::FETCH_ASSOC) ?: []; };
$whAudit = static function (string $action, string $target) use ($whDb): int { $s = $whDb->prepare('SELECT COUNT(*) FROM lms_audit WHERE action = ? AND target = ?'); $s->execute([$action, $target]); return (int) $s->fetchColumn(); };
$whQueued = static function (int $ep) use ($whDb): array { return $whDb->query('SELECT * FROM webhook_deliveries WHERE endpoint_id = ' . $ep . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) ?: []; };

/* ── signing ─────────────────────────────────────────────────────────── */
$s = 'whsec_test'; $b = '{"id":"evt_1","event":"x"}'; $ts = (string) $whT;
$sig = Webhooks::sign($s, $ts, $b);
ck('wh sign: sha256= + hex HMAC-SHA256 of "{ts}.{body}"', $sig === 'sha256=' . hash_hmac('sha256', $ts . '.' . $b, $s) && strlen($sig) === 71);
ck('wh verify: the right secret, body and a fresh timestamp pass', Webhooks::verify($s, $b, $ts, $sig, 300, $whT + 10));
ck('wh verify: a changed body fails', !Webhooks::verify($s, $b . ' ', $ts, $sig, 300, $whT));
ck('wh verify: a wrong secret fails', !Webhooks::verify('whsec_other', $b, $ts, $sig, 300, $whT));
ck('wh verify: a timestamp older than the window fails (replay)', !Webhooks::verify($s, $b, $ts, $sig, 300, $whT + 301));
ck('wh verify: the timestamp is part of what is signed', !Webhooks::verify($s, $b, (string) ($whT + 1), $sig, 300, $whT));
$docs = (string) file_get_contents(AV_ROOT . '/docs/webhooks.md');
ck('wh docs: a PHP and a Node verification snippet, with the replay window', str_contains($docs, "hash_hmac('sha256', \$ts . '.' . \$raw, \$secret)") && str_contains($docs, "crypto.createHmac('sha256'") && str_contains($docs, 'timingSafeEqual') && str_contains($docs, '<= 300'));

/* ── backoff ─────────────────────────────────────────────────────────── */
$bo = array_map([Webhooks::class, 'backoffSeconds'], range(1, 9));
ck('wh backoff: 1m, 4m, 16m, 64m, then growing to the cap', array_slice($bo, 0, 4) === [60, 240, 960, 3840] && $bo[4] === 15360);
ck('wh backoff: never above the cap, and never shrinks', max($bo) === Webhooks::BACKOFF_CAP && $bo === array_values(array_unique($bo) + $bo) && $bo == (function ($a) { sort($a); return $a; })($bo));

/* ── where a webhook may go (SSRF) ───────────────────────────────────── */
foreach ([
    'http://hooks.example.org/x'      => 'plain http',
    'https://127.0.0.1/x'             => 'loopback',
    'https://localhost/x'             => 'localhost',
    'https://[::1]/x'                 => 'IPv6 loopback',
    'https://10.0.0.5/x'              => 'private 10/8',
    'https://172.20.1.1/x'            => 'private 172.16/12',
    'https://169.254.169.254/latest'  => 'the cloud metadata address',
    'https://100.64.0.1/x'            => 'CGNAT',
    'https://[fd00::1]/x'             => 'IPv6 unique-local',
    'https://[fe80::1]/x'             => 'IPv6 link-local',
    'https://[::ffff:127.0.0.1]/x'    => 'IPv4-mapped loopback',
    'https://svc.internal/x'          => 'an internal name',
    'https://lan.example.org/x'       => 'a public name that resolves to a private address',
    'https://mixed.example.org/x'     => 'a name with one private address among public ones',
    'https://nowhere.example.org/x'   => 'a name that does not resolve',
    'ftp://hooks.example.org/x'       => 'another scheme',
    'hooks.example.org/x'             => 'no scheme',
] as $u => $why) {
    ck('wh ssrf: refuses ' . $why, !Webhooks::checkUrl($u)['ok']);
}
$ok = Webhooks::checkUrl('https://hooks.example.org/in');
ck('wh ssrf: a public https address passes, pinned to the address that was checked', $ok['ok'] && $ok['pin'] === 'hooks.example.org:443:93.184.216.34');
ck('wh ssrf: public addresses pass the address check', Webhooks::publicIp('8.8.8.8') && Webhooks::publicIp('2606:4700:4700::1111'));
putenv('AV_WEBHOOKS_ALLOW_LOCAL=1'); putenv('APP_ENV=production');
ck('wh ssrf: the local-development switch does nothing in production', !Webhooks::checkUrl('http://localhost:8080/x')['ok']);
putenv('APP_ENV=dev');
ck('wh ssrf: …and lets http://localhost through in development only', Webhooks::checkUrl('http://localhost:8080/x')['ok']);
putenv('AV_WEBHOOKS_ALLOW_LOCAL'); putenv('APP_ENV');
ck('wh ssrf: off by default', !Webhooks::checkUrl('http://localhost:8080/x')['ok']);

$before = (int) $whDb->query('SELECT COUNT(*) FROM webhook_endpoints')->fetchColumn();
$r = Webhooks::endpointSave(['url' => 'https://lan.example.org/hook', 'events' => '*']);
ck('wh save: a private target is refused with a reason, and nothing is stored',
    !$r['ok'] && str_contains($r['error'], 'private') && (int) $whDb->query('SELECT COUNT(*) FROM webhook_endpoints')->fetchColumn() === $before);
ck('wh save: http is refused', !Webhooks::endpointSave(['url' => 'http://hooks.example.org/hook'])['ok']);
ck('wh save: an event that may never leave is refused', !Webhooks::endpointSave(['url' => 'https://hooks.example.org/hook', 'events' => 'auth.otp.requested'])['ok']);

/* ── add an endpoint; the secret is shown once ───────────────────────── */
$a = Webhooks::endpointSave(['url' => 'https://hooks.example.org/a-' . $whTag, 'events' => 'diary.published,zzwh' . $whTag . '.*'], 'tester@afrovanguard.org.ng');
$aId = (int) ($a['id'] ?? 0);
ck('wh add: saved, with a generated secret returned once', $a['ok'] && $aId > 0 && str_starts_with((string) ($a['secret'] ?? ''), 'whsec_') && strlen($a['secret']) === 54);
$listed = array_values(array_filter(Webhooks::endpointsAll(), static fn($e) => (int) $e['id'] === $aId))[0] ?? [];
ck('wh add: the list never carries the secret, only its last four characters',
    $listed && !array_key_exists('secret', $listed) && !array_key_exists('secret_prev', $listed) && $listed['secret_hint'] === '…' . substr($a['secret'], -4)
    && !str_contains(json_encode(Webhooks::endpointsAll()), $a['secret']));
ck('wh add: audited, without the secret', $whAudit('endpoint_added', 'webhook:' . $aId) === 1
    && !(int) $whDb->query("SELECT COUNT(*) FROM lms_audit WHERE detail LIKE '%" . substr($a['secret'], 6, 20) . "%'")->fetchColumn());
$e2 = Webhooks::endpointSave(['id' => $aId, 'url' => 'https://hooks.example.org/a-' . $whTag, 'events' => 'diary.published,zzwh' . $whTag . '.*', 'enabled' => true]);
ck('wh edit: saving again keeps the secret and returns none', $e2['ok'] && !isset($e2['secret']) && $whEp($aId)['secret'] === $a['secret']);

/* ── emitting queues, and never sends ────────────────────────────────── */
$n0 = count($whCalls);
Events::emit('diary.published', ['slug' => 'wh-' . $whTag, 'title' => 'T']);
$q = $whQueued($aId);
ck('wh emit: a subscribed event queues one pending row for the endpoint', count($q) === 1 && $q[0]['status'] === 'pending' && $q[0]['event'] === 'diary.published');
ck('wh emit: nothing is sent inside the emitting request', count($whCalls) === $n0);
Events::emit('zzwh' . $whTag . '.thing', ['x' => 1]);
Events::emit('community.post', ['id' => 1]);
Events::emit('auth.otp.requested', ['email' => 'a@b.c']);
$evs = array_column($whQueued($aId), 'event');
ck('wh emit: a prefix subscription (name.*) takes its events', in_array('zzwh' . $whTag . '.thing', $evs, true));
ck('wh emit: an event the endpoint did not pick is not queued', !in_array('community.post', $evs, true));
ck('wh subscribe: * is the catalogue — not internal events, never auth/security ones',
    Webhooks::subscribes('*', 'diary.published') && Webhooks::subscribes('*', 'engage.digest.sent')
    && !Webhooks::subscribes('*', 'zzwh.internal') && !Webhooks::subscribes('*', 'auth.otp.requested') && !Webhooks::subscribes('auth.otp.requested', 'auth.otp.requested'));
ck('wh catalogue: the member-message events are there to subscribe to',
    isset(Events::catalog()['engage.affirmation.published'], Events::catalog()['engage.digest.sent'], Events::catalog()['engage.broadcast.sent'], Events::catalog()['engage.message.failed']));

/* ── the queue sends it, signed ──────────────────────────────────────── */
$first = (int) $q[0]['id'];
$whCalls = []; $whCode = 200;
ck('wh deliver: a 2xx is delivered', Webhooks::deliver($first));
$c = $whCalls[0] ?? ['h' => [], 'body' => '', 'opt' => []];
$env = json_decode($c['body'], true) ?: [];
ck('wh deliver: the body is the envelope {id, event, created_at, data}', str_starts_with((string) ($env['id'] ?? ''), 'evt_') && ($env['event'] ?? '') === 'diary.published'
    && ($env['created_at'] ?? '') === gmdate('c', $whT) && ($env['data']['slug'] ?? '') === 'wh-' . $whTag);
ck('wh deliver: the headers name the event, its id, the delivery and the time', ($c['h']['x-av-event'] ?? '') === 'diary.published'
    && ($c['h']['x-av-event-id'] ?? '') === $env['id'] && ($c['h']['x-av-delivery'] ?? '') === (string) $first && ($c['h']['x-av-timestamp'] ?? '') === (string) $whT);
ck('wh deliver: the signature verifies with the endpoint secret', Webhooks::verify($a['secret'], $c['body'], (string) ($c['h']['x-av-timestamp'] ?? ''), (string) ($c['h']['x-av-signature'] ?? ''), 300, $whT));
ck('wh deliver: the docs\' PHP check gives the same signature', ($c['h']['x-av-signature'] ?? '') === 'sha256=' . hash_hmac('sha256', $c['h']['x-av-timestamp'] . '.' . $c['body'], $a['secret']));
ck('wh deliver: short timeouts and the pinned address are used', ($c['opt']['timeout'] ?? 99) <= 10 && ($c['opt']['connect_timeout'] ?? 99) <= 5 && ($c['opt']['pin'] ?? '') === 'hooks.example.org:443:93.184.216.34');
$d = $whRow($first);
ck('wh log: delivered, with code, attempts and a duration recorded', $d['status'] === 'success' && (int) $d['last_code'] === 200 && (int) $d['attempts'] === 1 && array_key_exists('duration_ms', $d));
ck('wh deliver: a delivered row is not sent again', !Webhooks::deliver($first) && count($whCalls) === 1);

/* a row another sender holds is left alone */
$held = (int) $whQueued($aId)[1]['id'];
$whDb->prepare("UPDATE webhook_deliveries SET status = 'sending', next_attempt_at = ? WHERE id = ?")->execute([gmdate('Y-m-d H:i:s', $whT + 60), $held]);
$whCalls = [];
ck('wh claim: a row leased to another sender is not sent twice', !Webhooks::deliver($held) && !$whCalls);
Webhooks::$now = $whT + 61;
ck('wh claim: …but a lease that ran out (a crashed sender) is picked up', Webhooks::deliver($held) && count($whCalls) === 1);
Webhooks::$now = $whT;

/* ── retries, backoff, give up ───────────────────────────────────────── */
$bEp = Webhooks::endpointSave(['url' => 'https://hooks.example.org/b-' . $whTag, 'events' => 'zzwhb' . $whTag . '.*']);
$bId = (int) $bEp['id'];
Events::emit('zzwhb' . $whTag . '.retry', ['n' => 1]);
$bRow = (int) $whQueued($bId)[0]['id'];
$whCode = 500; $now = $whT;
Webhooks::$now = $now;
ck('wh retry: a 500 is not delivered', !Webhooks::deliver($bRow));
$d = $whRow($bRow);
ck('wh retry: scheduled after the first backoff, with the code and the receiver\'s words kept',
    $d['status'] === 'failed' && (int) $d['attempts'] === 1 && (int) $d['last_code'] === 500 && $d['next_attempt_at'] === gmdate('Y-m-d H:i:s', $now + 60) && str_contains($d['last_error'], 'upstream said no'));
$whCalls = [];
ck('wh retry: not sent again before it is due', !Webhooks::deliver($bRow) && !$whCalls && (int) $whRow($bRow)['attempts'] === 1);
$gaps = [];
for ($i = 2; $i <= Webhooks::MAX_ATTEMPTS; $i++) {
    $due = strtotime($whRow($bRow)['next_attempt_at'] . ' UTC');
    $gaps[] = $due - $now; $now = $due; Webhooks::$now = $now;
    Webhooks::deliver($bRow);
}
ck('wh retry: each gap is the backoff for that attempt', $gaps === array_map([Webhooks::class, 'backoffSeconds'], range(1, Webhooks::MAX_ATTEMPTS - 1)));
$d = $whRow($bRow);
ck('wh retry: after MAX_ATTEMPTS it is given up (no next try)', $d['status'] === 'dead' && (int) $d['attempts'] === Webhooks::MAX_ATTEMPTS && $d['next_attempt_at'] === '');
ck('wh retry: under the pause threshold the endpoint stays on', (int) $whEp($bId)['enabled'] === 1 && (int) $whEp($bId)['consecutive_failures'] === Webhooks::MAX_ATTEMPTS);
$whCode = 200;
$rr = Webhooks::retryDelivery($bRow);
ck('wh retry button: a failed delivery is sent again now and recorded', $rr['ok'] && $rr['code'] === 200 && $whRow($bRow)['status'] === 'success' && (int) $whRow($bRow)['attempts'] === 1);
ck('wh retry button: audited', $whAudit('delivery_retried', 'webhook_delivery:' . $bRow) === 1);
ck('wh retry button: a delivered one is refused', !Webhooks::retryDelivery($bRow)['ok']);
ck('wh success: resets the failures-in-a-row count', (int) $whEp($bId)['consecutive_failures'] === 0 && $whEp($bId)['last_success_at'] !== '');
$whCode = 302;
Events::emit('zzwhb' . $whTag . '.redirect', []);
$rd = (int) array_slice($whQueued($bId), -1)[0]['id'];
Webhooks::deliver($rd);
ck('wh deliver: a redirect is a failure and says why', $whRow($rd)['status'] === 'failed' && str_contains($whRow($rd)['last_error'], 'redirects are not followed'));
$whCode = 200; Webhooks::$now = $whT;

/* ── a send-time check: a name that now resolves privately is not sent to ── */
$cEp = Webhooks::endpointSave(['url' => 'https://rebind.example.org/c-' . $whTag, 'events' => 'zzwhc' . $whTag . '.*']);
$cId = (int) $cEp['id'];
$whDns['rebind.example.org'] = ['127.0.0.1'];
Events::emit('zzwhc' . $whTag . '.x', []);
$whCalls = [];
Webhooks::deliver((int) $whQueued($cId)[0]['id']);
ck('wh ssrf: re-checked before each send — a name rebound to loopback gets nothing', !$whCalls && str_contains($whQueued($cId)[0]['last_error'], 'Not sent'));
$whDns['rebind.example.org'] = ['93.184.216.35'];

/* ── test delivery ───────────────────────────────────────────────────── */
$whCalls = [];
$t = Webhooks::sendTest($cId);
$tr = $whRow((int) $t['delivery_id']);
ck('wh test: sent at once and the result returned', $t['ok'] && $t['code'] === 200 && count($whCalls) === 1 && ($whCalls[0]['h']['x-av-event'] ?? '') === 'webhook.test');
ck('wh test: recorded in the log as a test, with its code and duration', $tr['event'] === 'webhook.test' && (int) $tr['is_test'] === 1 && $tr['status'] === 'success' && (int) $tr['last_code'] === 200 && (int) $tr['attempts'] === 1);
ck('wh test: audited', $whAudit('test_sent', 'webhook:' . $cId) === 1);
$whCode = 404;
$fc = (int) $whEp($cId)['consecutive_failures'];
$t2 = Webhooks::sendTest($cId);
$tr2 = $whRow((int) $t2['delivery_id']);
ck('wh test: a failed test says why, is not retried by the queue, and does not count toward pausing',
    !$t2['ok'] && $t2['code'] === 404 && $tr2['status'] === 'dead' && $tr2['next_attempt_at'] === '' && (int) $whEp($cId)['consecutive_failures'] === $fc);
$whCode = 200;
$wl = Webhooks::recentDeliveries(200, $cId);
ck('wh log: the Studio list carries status, code, duration and error per delivery',
    $wl && isset($wl[0]['status'], $wl[0]['last_code'], $wl[0]['duration_ms'], $wl[0]['last_error'], $wl[0]['is_test']) && !isset($wl[0]['payload']));

/* ── auto-pause after N failures in a row ────────────────────────────── */
$pEp = Webhooks::endpointSave(['url' => 'https://hooks.example.org/p-' . $whTag, 'events' => 'zzwhp' . $whTag . '.*', 'enabled' => true]);
$pId = (int) $pEp['id'];
for ($i = 0; $i <= Webhooks::PAUSE_AFTER; $i++) Events::emit('zzwhp' . $whTag . '.n', ['i' => $i]);
$rows = $whQueued($pId);
ck('wh pause: setup — PAUSE_AFTER + 1 deliveries queued', count($rows) === Webhooks::PAUSE_AFTER + 1);
$whCode = 503; $whTold = [];
for ($i = 0; $i < Webhooks::PAUSE_AFTER - 1; $i++) Webhooks::deliver((int) $rows[$i]['id']);
ck('wh pause: one short of the threshold the endpoint is still on', (int) $whEp($pId)['enabled'] === 1 && !$whTold);
Webhooks::deliver((int) $rows[Webhooks::PAUSE_AFTER - 1]['id']);
$pe = $whEp($pId);
ck('wh pause: the Nth failure in a row pauses it, with the reason', (int) $pe['enabled'] === 0 && str_contains($pe['paused_reason'], (string) Webhooks::PAUSE_AFTER) && $pe['paused_at'] !== '');
ck('wh pause: people are told once', count($whTold) === 1 && $whTold[0][0] === $pId);
ck('wh pause: the trail records it', $whAudit('endpoint_paused', 'webhook:' . $pId) === 1);
$last = $whRow((int) $rows[Webhooks::PAUSE_AFTER]['id']);
ck('wh pause: what was waiting is held, not thrown away', $last['status'] === 'held');
ck('wh pause: earlier failures waiting for a retry are held too', $whRow((int) $rows[0]['id'])['status'] === 'held');
$whCalls = [];
Webhooks::$now = $whT + 86400;
Webhooks::runQueue(500);
ck('wh pause: the queue sends nothing to a paused endpoint', !array_filter($whCalls, static fn($c) => str_contains($c['url'], '/p-' . $whTag)));
Webhooks::$now = $whT;
$cnt = count($whQueued($pId));
Events::emit('zzwhp' . $whTag . '.n', ['late' => true]);
ck('wh pause: new events are not queued for it', count($whQueued($pId)) === $cnt);
ck('wh pause: retrying a held delivery asks for a resume first', str_contains((string) Webhooks::retryDelivery((int) $last['id'])['error'], 'Resume'));
$whCode = 200;
ck('wh pause: a test can be sent to a paused endpoint (to check a fix)', Webhooks::sendTest($pId)['ok'] && (int) $whEp($pId)['enabled'] === 0);
$res = Webhooks::resume($pId);
ck('wh resume: back on, count reset, every held delivery queued again', $res['ok'] && $res['requeued'] === Webhooks::PAUSE_AFTER + 1
    && (int) $whEp($pId)['enabled'] === 1 && (int) $whEp($pId)['consecutive_failures'] === 0 && $whEp($pId)['paused_reason'] === '');
ck('wh resume: audited; resuming twice is refused', $whAudit('endpoint_resumed', 'webhook:' . $pId) === 1 && !Webhooks::resume($pId)['ok']);
$whCalls = [];
Webhooks::runQueue(500);
ck('wh resume: the held deliveries go out on the next run', count(array_filter($whCalls, static fn($c) => str_contains($c['url'], '/p-' . $whTag))) === Webhooks::PAUSE_AFTER + 1
    && !array_filter($whQueued($pId), static fn($r) => $r['status'] !== 'success'));

/* ── rotation ────────────────────────────────────────────────────────── */
$rot = Webhooks::rotateSecret($aId);
ck('wh rotate: a new secret, returned once', $rot['ok'] && str_starts_with($rot['secret'], 'whsec_') && $rot['secret'] !== $a['secret'] && $whEp($aId)['secret'] === $rot['secret']);
ck('wh rotate: audited without either secret', $whAudit('secret_rotated', 'webhook:' . $aId) === 1);
Events::emit('diary.published', ['slug' => 'rot-' . $whTag]);
$whCalls = [];
Webhooks::deliver((int) array_slice($whQueued($aId), -1)[0]['id']);
$c = $whCalls[0] ?? ['h' => [], 'body' => ''];
ck('wh rotate: deliveries are signed with the new secret', Webhooks::verify($rot['secret'], $c['body'], $c['h']['x-av-timestamp'] ?? '', $c['h']['x-av-signature'] ?? '', 300, $whT));
ck('wh rotate: …and with the old one in X-AV-Signature-Previous during the grace day', Webhooks::verify($a['secret'], $c['body'], $c['h']['x-av-timestamp'] ?? '', $c['h']['x-av-signature-previous'] ?? '', 300, $whT));
Webhooks::$now = $whT + Webhooks::ROTATE_GRACE + 1;
Events::emit('diary.published', ['slug' => 'rot2-' . $whTag]);
$whCalls = [];
Webhooks::deliver((int) array_slice($whQueued($aId), -1)[0]['id']);
ck('wh rotate: after the grace day the old secret no longer signs', $whCalls && !isset($whCalls[0]['h']['x-av-signature-previous']));
Webhooks::$now = $whT;

/* ── the Studio wiring ───────────────────────────────────────────────── */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
preg_match('~\$managementOnly = \[(.*?)\n    \];~s', $api, $mo);
ck('wh studio: every webhook action is an admin\'s (management list)', isset($mo[1]) && !array_diff(['wh_list', 'wh_save', 'wh_delete', 'wh_test', 'wh_run', 'wh_rotate', 'wh_resume', 'wh_retry'], (preg_match_all("~'(wh_[a-z]+)'~", $mo[1], $m) ? $m[1] : [])));
ck('wh studio: saving goes through endpointSave\'s checks, not a looser http(s) pattern', !str_contains($api, "preg_match('#^https?://[^\\s]+\$#i'") && str_contains($api, 'Webhooks::endpointSave(['));
$app = (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('wh studio: test, rotate, resume, retry and copy are on the screen', str_contains($app, "post('wh_test'") && str_contains($app, "post('wh_rotate'") && str_contains($app, "post('wh_resume'") && str_contains($app, "post('wh_retry'") && str_contains($app, 'navigator.clipboard'));
ck('wh studio: the editor no longer shows or posts a secret', !str_contains($app, "\$('#w_secret').value") && !str_contains((string) file_get_contents(AV_ROOT . '/admin/index.php'), 'id="w_secret"'));
$cron = (string) file_get_contents(AV_ROOT . '/tasks/cron.php');
ck('wh cron: the scheduled jobs run the queue', str_contains($cron, 'Webhooks::runQueue('));

/* ── delete ──────────────────────────────────────────────────────────── */
foreach ([$aId, $bId, $cId, $pId] as $id) Webhooks::endpointDelete($id);
ck('wh delete: the endpoints and their logs are gone, and audited', !$whEp($aId) && !$whQueued($pId) && $whAudit('endpoint_deleted', 'webhook:' . $aId) === 1);
ck('wh delete: a missing endpoint is refused', !Webhooks::endpointDelete($aId)['ok']);

Webhooks::$transport = null; Webhooks::$resolver = null; Webhooks::$notifier = null; Webhooks::$now = null;
