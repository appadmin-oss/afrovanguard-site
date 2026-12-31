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

/* ── This month's use (ADR 0169) ──────────────────────────────────────── */
$mon = strtotime(gmdate('Y-m-01') . ' 12:00:00 UTC');
$msg = static fn (string $dir, string $st, string $who, int $t, string $tpl = '') => ['timestamp' => (string) $t, $dir === 'inbound' ? 'from' : 'to' => $who, 'type' => $tpl !== '' ? 'template' : 'text', 'kapso' => ['direction' => $dir, 'status' => $st]] + ($tpl !== '' ? ['template' => ['name' => $tpl]] : []);
$pagesServed = 0;
EngageChannels::$transport = static function (string $m, string $u, array $h, string $b) use (&$calls, &$pagesServed, $msg, $mon): array {
    $calls[] = [$m, $u]; $pagesServed++;
    $q = []; parse_str((string) parse_url($u, PHP_URL_QUERY), $q);
    if (($q['after'] ?? '') === '') return ['status' => 200, 'error' => '', 'body' => json_encode(['data' => [
        $msg('outbound', 'delivered', '2348011112222', $mon + 3600, 'av_member_update'), $msg('outbound', 'failed', '2348011112222', $mon + 3500, 'av_member_update'),
        $msg('inbound', 'received', '2348033334444', $mon + 3400)], 'paging' => ['cursors' => ['after' => 'p2']]])];
    return ['status' => 200, 'error' => '', 'body' => json_encode(['data' => [
        $msg('outbound', 'sent', '2348011112222', $mon + 100, 'av_member_love'), $msg('outbound', 'sent', '2348055556666', $mon - 86400 * 3, 'av_member_love')], 'paging' => ['cursors' => ['after' => 'p3']]])];
};
$u = EngageChannels::waUsage();
ck('usage: counts this month only, across pages, and stops at last month', $u['ok'] && $u['total'] === 4 && $u['complete'] && $pagesServed === 2);
ck('usage: by direction, status and kind', ($u['direction']['outbound'] ?? 0) === 3 && ($u['direction']['inbound'] ?? 0) === 1 && ($u['status']['failed'] ?? 0) === 1 && ($u['kind']['template av_member_update'] ?? 0) === 2 && ($u['kind']['text'] ?? 0) === 1);
ck('usage: the number written to most comes first, masked', array_key_first($u['top_to']) === '+234 ••• ••• 2222' && $u['top_to']['+234 ••• ••• 2222'] === 3 && isset($u['top_to']['+234 ••• ••• 4444 (wrote in)']));
EngageChannels::$transport = static function (string $m, string $u, array $h, string $b) use (&$calls): array { $calls[] = [$m, $u]; return ['status' => 401, 'body' => '', 'error' => '']; };
$u = EngageChannels::waUsage();
ck('usage: a refused key is reported, not shown as nothing used', !$u['ok'] && str_contains($u['error'], '401'));
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('usage: the Studio action is POST-only, management-only and audited', preg_match("/'engage_wa_failures', 'engage_wa_usage'/", $api) && str_contains($api, "AdminAudit::log('engage', 'wa_usage'"));

/* ── Not set up: nothing leaves ────────────────────────────────────────── */
putenv('AV_KAPSO_API_KEY');
$n = count($calls);
ck('refuse: WhatsApp not set up, so no check calls Kapso', !EngageChannels::waDelivery('wamid.Y')['ok'] && !EngageChannels::waFailures()['ok'] && !EngageChannels::waUsage()['ok'] && count($calls) === $n);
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

/* ── ADR 0165: numbers the profile form accepts, WhatsApp reads too ────── */
ck('format: "+234 0803…" (country code and local 0) is read', EngageChannels::e164('+234 0803 123 4567') === '+2348031234567' && EngageChannels::e164('2340803 123 4567') === '+2348031234567');
ck('format: a Nigerian mobile without its 0 is read', EngageChannels::e164('803 123 4567') === '+2348031234567');
ck('format: a foreign number with country code but no + is read', EngageChannels::e164('44 7700 900123') === '+447700900123');
ck('format: still refused: too short, a US number without its 1, a wrong-length 234', EngageChannels::e164('12345') === null && EngageChannels::e164('212 555 0100') === null && EngageChannels::e164('234803123') === null);
foreach (['0803 123 4567', '+234 0803 123 4567', '8031234567', '+44 7700 900123', '447700900123'] as $typed)
    if (MemberSetup::phoneOk($typed)) ck("format: what the profile form takes is readable for WhatsApp: $typed", EngageChannels::e164(MemberRoster::cleanPhone($typed)) !== null);

/* People record fallback and the reach counts */
$pdo = Database::pdo();
MemberRoster::ensure(); av_team_ensure($pdo); Engage::ensure();
$mk = static function (string $tag) use ($pdo, $sfx): int {
    $email = "wareach$tag$sfx@example.org";
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, 'x', 'member', 'active')")->execute(["WA $tag", $email]);
    return (int) $pdo->lastInsertId();
};
$uPeople = $mk('people'); $uNone = $mk('none'); $uBad = $mk('bad');
$pdo->prepare("INSERT INTO team (name, email, phone) VALUES (?, ?, ?)")->execute(['WA people', "wareachpeople$sfx@example.org", '0803 765 4321']);
$pdo->prepare("INSERT INTO member_profiles (user_id, phone, centre, joined_on, notes, work_roles, about, source, updated_at) VALUES (?, ?, '', '', '', '', '', 'self', ?)")->execute([$uBad, '12345', gmdate('Y-m-d H:i:s')]);
$pr = Engage::prefs($uPeople);
ck('people: a number only on the People record is used, and WhatsApp is on for them by default', $pr['phone'] === '0803 765 4321' && in_array('whatsapp', $pr['channels'], true));
ck('people: no number anywhere, no WhatsApp', Engage::prefs($uNone)['phone'] === '' && !in_array('whatsapp', Engage::prefs($uNone)['channels'], true));
$ref = new ReflectionProperty(Engage::class, 'only'); $ref->setAccessible(true); $was = $ref->getValue();
$ref->setValue(null, [$uPeople, $uNone, $uBad]);
$isMember = count(Engage::members()) === 3;
$reach = Engage::waReach();
$ref->setValue(null, $was);
if ($isMember) ck('reach: each member counted once, under the right reason', $reach['members'] === 3 && $reach['reachable'] === 1 && $reach['from_people'] === 1 && $reach['no_phone'] === 1 && $reach['unreadable'] === 1);
else ck('reach: test accounts count as members here', false);
$c = (string) file_get_contents(AV_ROOT . '/admin/api.php');
preg_match('/\$managementOnly = \[(.*?)\];/s', $c, $mo2);
$at = strpos($c, "case 'engage_wa_reach'"); $body = $at === false ? '' : substr($c, $at, (int) strpos($c, 'case ', $at + 6) - $at);
ck('studio: the reach count is management-only, POST and audited', str_contains($mo2[1] ?? '', "'engage_wa_reach'") && str_contains($body, "\$method !== 'POST'") && str_contains($body, 'AdminAudit::log('));
