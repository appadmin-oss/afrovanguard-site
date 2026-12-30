<?php
/**
 * tests/engagewadelivery.test.php — accepted is not delivered (ADR 0164).
 *
 * Kapso answers 200 when Meta accepts a WhatsApp; Meta can refuse delivery seconds
 * later. The Studio asks Kapso what happened: one message by id, and the recent
 * failures, each with Meta's code and what it means. Staff-only, POST, audited;
 * phone numbers come back masked; no call is made when WhatsApp is not set up.
 */
declare(strict_types=1);

$sfx = random_int(100000, 999999);
putenv('AV_KAPSO_API_KEY=testkey' . $sfx);
putenv('AV_KAPSO_PHONE_NUMBER_ID=pn' . $sfx);
$calls = [];
$reply = ['status' => 200, 'body' => '{}', 'error' => ''];
EngageChannels::$transport = static function (string $m, string $u, array $h, string $b) use (&$calls, &$reply): array { $calls[] = [$m, $u, $h]; return $reply; };

$failed = ['data' => ['id' => 'wamid.X' . $sfx, 'timestamp' => '1798600000', 'kapso' => ['status' => 'failed', 'statuses' => [
    ['id' => 'wamid.X' . $sfx, 'status' => 'sent', 'timestamp' => '1798600001', 'recipient_id' => '2348031234567'],
    ['id' => 'wamid.X' . $sfx, 'status' => 'failed', 'timestamp' => '1798600005', 'recipient_id' => '2348031234567',
     'errors' => [['code' => 131042, 'title' => 'Business eligibility payment issue', 'message' => 'Payment issue']]],
]]]];

/* ── One message ───────────────────────────────────────────────────────── */
$reply = ['status' => 200, 'body' => json_encode($failed), 'error' => ''];
$r = EngageChannels::waDelivery('wamid.X' . $sfx);
ck('check: a refused message reads as failed, with Meta\'s code, its words and what to do', $r['ok'] && $r['status'] === 'failed' && $r['code'] === '131042'
   && $r['reason'] === 'Business eligibility payment issue: Payment issue' && str_contains($r['meaning'], 'payment method'));
ck('check: asks Kapso\'s platform record for that id, with the key in a header', $calls && $calls[0][0] === 'GET'
   && $calls[0][1] === 'https://api.kapso.ai/platform/v1/whatsapp/messages/wamid.X' . $sfx && in_array('X-API-Key: testkey' . $sfx, $calls[0][2], true));
ck('check: the number comes back masked, the time readable', $r['to'] === '+234 ••• ••• 4567' && $r['at'] === gmdate('Y-m-d H:i', 1798600005) . ' UTC');

$reply = ['status' => 200, 'body' => json_encode(['data' => ['id' => 'w', 'kapso' => ['status' => 'delivered', 'statuses' => [['status' => 'delivered', 'recipient_id' => '447700900123']]]]]), 'error' => ''];
$r = EngageChannels::waDelivery('w');
ck('check: a delivered message has no error', $r['ok'] && $r['status'] === 'delivered' && $r['code'] === '' && $r['meaning'] === '');

$reply = ['status' => 404, 'body' => '{}', 'error' => ''];
$r = EngageChannels::waDelivery('wamid.unknown');
ck('check: an id Kapso has not recorded yet says to wait, not that it failed', !$r['ok'] && $r['status'] === '' && str_contains($r['error'], 'Wait'));
$n = count($calls);
$r = EngageChannels::waDelivery('');
ck('refuse: no id, no call', !$r['ok'] && count($calls) === $n);
$r = EngageChannels::waDelivery(str_repeat('a', 201));
ck('refuse: an over-long id, no call', !$r['ok'] && count($calls) === $n);

/* ── Recent failures ───────────────────────────────────────────────────── */
$reply = ['status' => 200, 'body' => json_encode(['data' => [$failed['data'], ['kapso' => ['status' => 'failed', 'statuses' => [['recipient_id' => '2349037776318', 'errors' => [['code' => 132001, 'title' => 'Template name does not exist in the translation']]]]]]]]), 'error' => ''];
$f = EngageChannels::waFailures(500);
$q = []; parse_str((string) parse_url((string) end($calls)[1], PHP_URL_QUERY), $q);
ck('failures: lists outbound failed messages for this number only, at most 100', $f['ok'] && count($f['items']) === 2
   && $q === ['phone_number_id' => 'pn' . $sfx, 'direction' => 'outbound', 'status' => 'failed', 'limit' => '100']);
ck('failures: each carries the code and what it means', $f['items'][1]['code'] === '132001' && str_contains($f['items'][1]['meaning'], 'not approved') && $f['items'][1]['to'] === '+234 ••• ••• 6318');
$reply = ['status' => 401, 'body' => '{"error":"bad key"}', 'error' => ''];
$f = EngageChannels::waFailures();
ck('failures: a refused key is reported, not shown as "no failures"', !$f['ok'] && $f['items'] === [] && str_contains($f['error'], '401'));

/* ── Not set up: nothing leaves ────────────────────────────────────────── */
putenv('AV_KAPSO_API_KEY');
$n = count($calls);
ck('refuse: WhatsApp not set up, so neither check calls Kapso', !EngageChannels::waDelivery('wamid.Y')['ok'] && !EngageChannels::waFailures()['ok'] && count($calls) === $n);
EngageChannels::$transport = null; putenv('AV_KAPSO_PHONE_NUMBER_ID');

/* ── Studio: staff-only, POST, CSRF, audited ───────────────────────────── */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
preg_match('/\$managementOnly = \[(.*?)\];/s', $api, $mo);
$case = static function (string $c) use ($api): string { $at = strpos($api, "case '$c'"); return $at === false ? '' : substr($api, $at, (int) strpos($api, 'case ', $at + 6) - $at); };
foreach (['engage_wa_check', 'engage_wa_failures'] as $c) {
    ck("studio: $c is management-only, POST-only (so CSRF-checked) and audited", isset($mo[1]) && str_contains($mo[1], "'$c'")
       && preg_match("/case '$c': \{\s*if \(\\\$method !== 'POST'\)/", $api) === 1 && str_contains($case($c), 'AdminAudit::log(')
       && str_contains($api, 'if ($writing && !av_admin_bearer_ok()) av_csrf_require();'));
}
ck('studio: the WhatsApp test hands back the message id so delivery can be checked', str_contains($case('engage_test'), "'ref' => \$ch === 'whatsapp'"));
$js = (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('studio: the test checks delivery, and the button lists failures', str_contains($js, "post('engage_wa_check'") && str_contains($js, "post('engage_wa_failures'")
   && str_contains((string) file_get_contents(AV_ROOT . '/admin/index.php'), 'Show failed WhatsApp messages'));
