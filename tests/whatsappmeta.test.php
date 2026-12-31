<?php
/**
 * tests/whatsappmeta.test.php — WhatsApp straight to Meta's Cloud API (ADR 0170).
 *
 * Provider meta sends to graph.facebook.com with a Bearer token, never Kapso's key;
 * provider kapso is unchanged. Meta's webhook is refused without the right verify
 * token or signature, keeps only our own number's news, masks numbers, and feeds
 * the Studio's delivery, failures and usage checks.
 */
declare(strict_types=1);

$sfx = random_int(100000, 999999);
$pn = 'pn' . $sfx;
putenv('AV_KAPSO_API_KEY=kapkey' . $sfx);
putenv('AV_KAPSO_PHONE_NUMBER_ID=' . $pn);
putenv('AV_KAPSO_WABA_ID=waba' . $sfx);
putenv('AV_META_WA_TOKEN=');
putenv('AV_META_APP_SECRET=sec' . $sfx);
putenv('AV_META_VERIFY_TOKEN=vt' . $sfx);
$calls = [];
$reply = ['status' => 200, 'body' => json_encode(['messages' => [['id' => 'wamid.M' . $sfx]]]), 'error' => ''];
EngageChannels::$transport = static function (string $m, string $u, array $h, string $b) use (&$calls, &$reply): array { $calls[] = [$m, $u, $h, $b]; return $reply; };
$msg = ['phone' => '+2348031234567', 'title' => 'Hello', 'body' => 'Test'];

/* ── Choosing the provider ─────────────────────────────────────────── */
putenv('AV_WA_PROVIDER=');
ck('provider: blank means kapso, as before', EngageChannels::waProvider() === 'kapso');
$r = EngageChannels::send('whatsapp', $msg);
ck('kapso: still sends to Kapso with its key', !empty($r['ok']) && str_starts_with($calls[0][1], 'https://api.kapso.ai/meta/whatsapp/v24.0/' . $pn . '/messages')
   && in_array('X-API-Key: kapkey' . $sfx, $calls[0][2], true) && ($r['provider'] ?? '') === 'kapso');

putenv('AV_WA_PROVIDER=meta');
ck('provider: meta', EngageChannels::waProvider() === 'meta');
ck('refuse: meta with no token is not ready, even with a Kapso key set', !EngageChannels::whatsappReady());
$n = count($calls);
$r = EngageChannels::send('whatsapp', $msg);
ck('refuse: meta with no token makes no call', empty($r['ok']) && count($calls) === $n);
$t = EngageChannels::templateStatuses();
ck('refuse: template status needs the Meta token too, no call', empty($t['ok']) && count($calls) === $n);

putenv('AV_META_WA_TOKEN=metatok' . $sfx);
ck('meta: ready with token and number ID', EngageChannels::whatsappReady());
$r = EngageChannels::send('whatsapp', $msg);
$c = end($calls);
ck('meta: sends to graph.facebook.com for our number', $c[1] === 'https://graph.facebook.com/v24.0/' . $pn . '/messages');
ck('meta: a Bearer token, and never the Kapso key', in_array('Authorization: Bearer metatok' . $sfx, $c[2], true) && !preg_grep('/kapkey/', $c[2]));
ck('meta: Meta\'s message id is kept, provider says meta', !empty($r['ok']) && ($r['provider'] ?? '') === 'meta' && ($r['ref'] ?? $r['id'] ?? '') === 'wamid.M' . $sfx);
$reply = ['status' => 200, 'body' => json_encode(['data' => [], 'paging' => []]), 'error' => ''];
EngageChannels::templateStatuses();
ck('meta: template statuses are read from Meta with the token', str_starts_with(end($calls)[1], 'https://graph.facebook.com/v24.0/waba' . $sfx . '/message_templates')
   && in_array('Authorization: Bearer metatok' . $sfx, end($calls)[2], true));

/* ── Webhook handshake ─────────────────────────────────────────────── */
[$code, $body] = WhatsAppWebhook::verify(['hub_mode' => 'subscribe', 'hub_verify_token' => 'vt' . $sfx, 'hub_challenge' => '12345']);
ck('verify: the right token echoes the challenge', $code === 200 && $body === '12345');
[$code] = WhatsAppWebhook::verify(['hub_mode' => 'subscribe', 'hub_verify_token' => 'wrong', 'hub_challenge' => '12345']);
ck('refuse: a wrong verify token', $code === 403);
putenv('AV_META_VERIFY_TOKEN=');
[$code] = WhatsAppWebhook::verify(['hub_mode' => 'subscribe', 'hub_verify_token' => '', 'hub_challenge' => '12345']);
ck('refuse: no verify token set means no handshake, even with a blank guess', $code === 403);
putenv('AV_META_VERIFY_TOKEN=vt' . $sfx);
[$code] = WhatsAppWebhook::verify(['hub_mode' => 'subscribe', 'hub_verify_token' => 'vt' . $sfx, 'hub_challenge' => '<script>']);
ck('refuse: a challenge that is not plain text is not echoed', $code === 403);

/* ── Webhook reports ───────────────────────────────────────────────── */
$ts = time();
$ev = static fn (string $pnid, array $value) => json_encode(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => ['metadata' => ['phone_number_id' => $pnid]] + $value]]]]]);
$failed = $ev($pn, ['statuses' => [['id' => 'wamid.F' . $sfx, 'status' => 'failed', 'timestamp' => (string) $ts, 'recipient_id' => '2348031234567',
    'errors' => [['code' => 131042, 'title' => 'Business eligibility payment issue', 'error_data' => ['details' => 'No payment method']]]]]]);
$sign = static fn (string $raw, string $key) => 'sha256=' . hash_hmac('sha256', $raw, $key);
$count = static function () use ($sfx): int { WhatsAppWebhook::ensure(); return (int) Database::pdo()->query("SELECT COUNT(*) FROM wa_events WHERE wamid LIKE '%" . $sfx . "'")->fetchColumn(); };

[$code] = WhatsAppWebhook::receive($failed, '');
ck('refuse: an unsigned report is not kept', $code === 403 && $count() === 0);
[$code] = WhatsAppWebhook::receive($failed, $sign($failed, 'not-the-secret'));
ck('refuse: a report signed with another key is not kept', $code === 403 && $count() === 0);
[$code] = WhatsAppWebhook::receive($failed . ' ', $sign($failed, 'sec' . $sfx));
ck('refuse: a body changed after signing is not kept', $code === 403 && $count() === 0);
putenv('AV_META_APP_SECRET=');
[$code] = WhatsAppWebhook::receive($failed, $sign($failed, ''));
ck('refuse: no app secret set means nothing is kept', $code === 503 && $count() === 0);
putenv('AV_META_APP_SECRET=sec' . $sfx);
$other = $ev('someoneelse', ['statuses' => [['id' => 'wamid.O' . $sfx, 'status' => 'delivered', 'timestamp' => (string) $ts, 'recipient_id' => '1']]]);
[$code, , $kept] = WhatsAppWebhook::receive($other, $sign($other, 'sec' . $sfx));
ck('refuse: another number\'s report is accepted but not kept', $code === 200 && $kept === 0 && $count() === 0);

[$code, , $kept] = WhatsAppWebhook::receive($failed, $sign($failed, 'sec' . $sfx));
ck('report: a signed failure for our number is kept', $code === 200 && $kept === 1 && $count() === 1);
$row = Database::pdo()->query("SELECT who FROM wa_events WHERE wamid = 'wamid.F" . $sfx . "'")->fetchColumn();
ck('report: the number is stored masked, never whole', $row === '+234 ••• ••• 4567');

$d = EngageChannels::waDelivery('wamid.F' . $sfx);
ck('delivery: read from our own record under meta, with the code and what to do', !empty($d['ok']) && $d['status'] === 'failed' && $d['code'] === '131042'
   && str_contains($d['reason'], 'No payment method') && str_contains($d['meaning'], 'payment method'));
$d = EngageChannels::waDelivery('wamid.none' . $sfx);
ck('delivery: an id Meta has not reported says to wait', empty($d['ok']) && str_contains($d['error'], 'Wait'));
$f = EngageChannels::waFailures(100);
ck('failures: the failure is listed, masked', !empty($f['ok']) && (bool) array_filter($f['items'], static fn ($i) => $i['code'] === '131042' && $i['to'] === '+234 ••• ••• 4567'));

$in = $ev($pn, ['messages' => [['id' => 'wamid.I' . $sfx, 'from' => '2349037776318', 'type' => 'text', 'timestamp' => (string) $ts]]]);
WhatsAppWebhook::receive($in, $sign($in, 'sec' . $sfx));
$u = EngageChannels::waUsage();
ck('usage: counts outbound and inbound from our record', !empty($u['ok']) && ($u['direction']['outbound'] ?? 0) >= 1 && ($u['direction']['inbound'] ?? 0) >= 1);
ck('usage: no number shown whole', !preg_grep('/\d{7,}/', array_keys($u['top_to'])));

putenv('AV_WA_PROVIDER='); putenv('AV_META_WA_TOKEN='); putenv('AV_META_APP_SECRET='); putenv('AV_META_VERIFY_TOKEN=');
EngageChannels::$transport = null;
