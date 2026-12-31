<?php
/**
 * tests/engagetemplates.test.php — the Studio's message templates (lib/EngageTemplates.php).
 *
 * Every default is seeded once and is usable as written; seeding never undoes
 * a staff edit or a retirement; a template cannot carry a bad placeholder or
 * link; the Studio actions are staff-only, CSRF-guarded and audited; and a
 * broadcast cannot go out with [fill-in] words left in it.
 */
declare(strict_types=1);

$pdo = Database::pdo();
EngageTemplates::ensure();
$sfx = random_int(100000, 999999);
$by = 'tpltest' . $sfx;

/* ── Seeded, and every default is fit to send ──────────────────────────── */
$keys = array_map('strval', $pdo->query('SELECT tkey FROM engage_templates')->fetchAll(PDO::FETCH_COLUMN));
$want = array_merge(...array_map('array_keys', array_values(EngageTemplates::DEFAULTS)));
$want = array_merge($want, array_keys(YearLetter::TEMPLATES));
ck('seed: every everyday and year-end template is in the table', !array_diff($want, $keys) && count($want) >= 18);
$okD = true; $bad = '';
foreach (EngageTemplates::DEFAULTS as $g => $list) foreach ($list as $k => $t) {
    $fits = isset($t['label'], $t['title'], $t['body'], $t['sms'], $t['cta']) && mb_strlen($t['sms']) <= 300
        && str_contains($t['sms'], '{portal}') && str_contains($t['title'] . $t['body'], '{first}')
        && !preg_match('/\{(?!(?:' . implode('|', EngageBroadcasts::PLACEHOLDERS) . ')\})[a-z_]+\}/', $t['title'] . $t['body'] . $t['sms']);
    if (!$fits) { $okD = false; $bad .= $k . ' '; }
}
ck('defaults: each has every field, one short WhatsApp text with the portal link, the member\'s name, and only known placeholders ' . $bad, $okD);
$all = json_encode(EngageTemplates::DEFAULTS);
ck('defaults: none names an amount or shames anyone', !preg_match('/₦|NGN|\bowe|\bfailed|\blazy|\bmissed\b/i', $all));

/* ── Seeding is safe to run again ──────────────────────────────────────── */
$wk = $pdo->query("SELECT id FROM engage_templates WHERE tkey = 'week_ahead'")->fetchColumn();
$pdo->prepare('UPDATE engage_templates SET title = ?, updated_by = ? WHERE id = ?')->execute(['Edited ' . $sfx, 'staff@test', $wk]);   /* as save() records it */
$pdo->prepare("UPDATE engage_templates SET retired = 1 WHERE tkey = 'feedback'")->execute();
$added = EngageTemplates::seed();
ck('seed again: adds nothing, keeps a staff edit, and does not bring back a retired one',
   $added === 0 && $pdo->query("SELECT title FROM engage_templates WHERE id = " . (int) $wk)->fetchColumn() === 'Edited ' . $sfx
   && (int) $pdo->query("SELECT retired FROM engage_templates WHERE tkey = 'feedback'")->fetchColumn() === 1
   && (int) $pdo->query("SELECT COUNT(*) FROM engage_templates WHERE tkey = 'feedback'")->fetchColumn() === 1);
$list = EngageTemplates::all();
ck('the picker: lists what is in use, everyday first and year-end last', !in_array('feedback', array_column($list, 'label'), true)
   && reset($list)['group'] === 'Everyday' && end($list)['group'] === EngageTemplates::YEAR_END);
$pdo->prepare("UPDATE engage_templates SET retired = 0 WHERE tkey = 'feedback'")->execute();
$pdo->prepare('UPDATE engage_templates SET title = ? WHERE id = ?')->execute([EngageTemplates::DEFAULTS['Everyday']['week_ahead']['title'], $wk]);

/* ── Saving and retiring ───────────────────────────────────────────────── */
$form = ['label' => 'Test ' . $sfx, 'title' => 'Hello {first}', 'body' => 'A message long enough to keep, {first}.', 'sms_body' => 'Hi {first}: {portal}', 'url' => '{portal}', 'cta' => 'Open'];
$r = EngageTemplates::save(0, $form, $by);
$tid = (int) ($r['id'] ?? 0);
ck('save: a new template goes into the picker', $r['ok'] && isset($r['templates'][$tid]) && $r['templates'][$tid]['label'] === 'Test ' . $sfx);
ck('save: refuses a placeholder it cannot fill', !EngageTemplates::save(0, ['label' => 'X' . $sfx] + ['title' => 'Hi {nickname}'] + $form, $by)['ok']);
ck('save: refuses a link that is not {portal}, / or https://', !EngageTemplates::save(0, ['label' => 'Y' . $sfx, 'url' => 'javascript:alert(1)'] + $form, $by)['ok']);
ck('save: refuses a second template with the same name', !EngageTemplates::save(0, $form, $by)['ok']);
ck('save: refuses a nameless or empty one', !EngageTemplates::save(0, ['label' => ''] + $form, $by)['ok'] && !EngageTemplates::save(0, ['label' => 'Z' . $sfx, 'body' => 'short'] + $form, $by)['ok']);
$u = EngageTemplates::save($tid, ['title' => 'Changed {first}'] + $form, $by);
ck('save: updating keeps the same template', $u['ok'] && $u['id'] === $tid && $u['templates'][$tid]['title'] === 'Changed {first}');
$aud = (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE action IN ('template.save','template.retire') AND detail LIKE " . $pdo->quote('%' . $sfx))->fetchColumn();
$x = EngageTemplates::retire($tid, $by);
ck('retire: it leaves the picker, and a second retire is refused', $x['ok'] && !isset($x['templates'][$tid]) && !EngageTemplates::retire($tid, $by)['ok']);
ck('save: a retired template cannot be updated', !EngageTemplates::save($tid, $form + ['label' => 'Again ' . $sfx], $by)['ok']);
$aud2 = (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE action IN ('template.save','template.retire') AND detail LIKE " . $pdo->quote('%' . $sfx))->fetchColumn();
ck('audit: every save and retire is logged', $aud === 2 && $aud2 === 3);

/* ── The Studio actions ────────────────────────────────────────────────── */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('Studio: the actions are staff capabilities, writes are POST only, and go through the shared CSRF check (the list only reads)',
   str_contains($api, "'engage_tpl_list', 'engage_tpl_save', 'engage_tpl_retire',") && substr_count($api, "case 'engage_tpl_") === 3
   && preg_match("/case 'engage_tpl_list': \{\s*json_out\(\['ok' => true, 'templates' => \(object\) EngageTemplates::all\(\)\]\);\s*\}/", $api) === 1
   && preg_match("/case 'engage_tpl_save': \{\s*if \(\\\$method !== 'POST'\)/", $api) === 1 && str_contains($api, 'if ($writing && !av_admin_bearer_ok()) av_csrf_require();'));
$js = (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('Studio: template names go into the picker as text, never as HTML', str_contains($js, 'o.textContent = list[id].label;') && !preg_match('/engBcTpl[^\n]*innerHTML/', $js));
ck('Studio: the migration and bootstrap load it', is_file(AV_ROOT . '/db/migrations/0056_engage_templates.php') && str_contains((string) file_get_contents(AV_ROOT . '/lib/bootstrap.php'), "require_once __DIR__ . '/EngageTemplates.php';"));

/* ── A broadcast never goes out with [fill-in] words ───────────────────── */
$clean = new ReflectionMethod('EngageBroadcasts', 'clean'); $clean->setAccessible(true);
$e = $clean->invoke(null, ['title' => 'Hi {first}', 'body' => 'We meet today at [time], see you there {first}.', 'list_id' => 0])['err'];
$ok = $clean->invoke(null, ['title' => 'Hi {first}', 'body' => 'We meet today at 4pm, see you there {first}.', 'list_id' => 0])['err'];
ck('broadcast: [brackets] left in are refused; filled in, it passes that check', str_contains($e, 'Fill in [time]') && !str_contains($ok, 'Fill in'));

$pdo->prepare('DELETE FROM engage_templates WHERE label LIKE ?')->execute(['%' . $sfx]);
/* The audit trail is sealed (AdminAudit::seal): its rows stay. */

/* ── WhatsApp (Meta) versions: what Meta rejected (owner, 2026-12-22: "parameters are missing brackets or contain text instead of numerals") ── */
$metaBad = [];
foreach (EngageTemplates::metaAll() as $mt) foreach (EngageTemplates::metaProblems($mt['body'], $mt['samples']) as $pr) $metaBad[] = $mt['name'] . ': ' . $pr;
ck('Meta: every template converts to a body Meta accepts ' . implode('; ', $metaBad), !$metaBad && count(EngageTemplates::metaAll()) >= 19);
ck('Meta: the Studio\'s own template (heading {{1}}, message {{2}}) is accepted too, with two samples', !EngageTemplates::metaProblems(EngageChannels::WA_BODY, EngageChannels::WA_SAMPLES) && count(EngageChannels::WA_SAMPLES) === 2);
$mtA = EngageTemplates::metaAll()['meeting_today'];
ck('Meta: Studio placeholders and [fill-ins] become {{1}}, {{2}} … in order, each with a sample, and {portal} the real link',
   !preg_match('/\{(?!\{)[a-z]|\[/', $mtA['body']) && str_contains($mtA['body'], '{{1}}') && str_contains($mtA['body'], '{{4}}') && count($mtA['samples']) === 4 && str_contains($mtA['body'], EngagePersonal::portalUrl()));
$refused = static fn (string $b, array $s): bool => EngageTemplates::metaProblems($b, $s) !== [];
ck('Meta checker: refuses a Studio placeholder, a single bracket, numbers out of order and a missing sample',
   $refused('Hi {first}, your week is ready for you to see now and act on.', []) && $refused('Hi [name], your week is ready for you to see now and act on.', [])
   && $refused('Hi {{2}} and {{1}}, your week is ready for you to see now and act on today.', ['a', 'b']) && $refused('Hi {{1}}, your week is ready for you to see now and act on.', []));
ck('Meta checker: refuses a body that starts or ends on a parameter, two side by side, or too many for its length',
   $refused('{{1}}, your week is ready for you to see now and act on.', ['a']) && $refused('Your week is ready for you to see now, and act on it {{1}}.', ['a'])
   && $refused('Hi {{1}}, {{2}} is ready for you to see now and to act on it today.', ['a', 'b']) && $refused('Hi {{1}} at {{2}} on {{3}} ok.', ['a', 'b', 'c']));
ck('Meta checker: accepts a well-formed body', !$refused('Hi {{1}}, your week with Afrovanguard is ready for you to see now. Thank you.', ['Amaka']));
exec(PHP_BINARY . ' ' . escapeshellarg(AV_ROOT . '/tools/build-meta-templates.php') . ' --check', $o, $rc);
ck('Meta: the ready-to-submit guide is current (php tools/build-meta-templates.php)', $rc === 0);
$endsOn = EngageTemplates::forMeta('x_test', ['sms' => 'Your week with Afrovanguard is ready to see now, {first}', 'label' => 'x']);
ck('Meta: a message that would end on a parameter gets closing words, so Meta accepts it', !EngageTemplates::metaProblems($endsOn['body'], $endsOn['samples']) && str_ends_with($endsOn['body'], 'Thank you.'));

$coiT = EngageTemplates::metaQueue()[EngageChannels::WA_COI_TEMPLATE] ?? null;
ck('button template: the circle invitation is in the list sent to Meta, with its URL button', $coiT && !EngageTemplates::metaProblems($coiT['body'], $coiT['samples'])
   && ($coiT['buttons'][0]['type'] ?? '') === 'URL' && ($coiT['buttons'][0]['text'] ?? '') === 'Claim my seat' && str_ends_with((string) $coiT['buttons'][0]['url'], '/portal/go.php?{{1}}') && !empty($coiT['buttons'][0]['example'][0]));
/* ── Sending them all to Meta for review (owner: "a place to bulk send for approval") ── */
$pdo->exec('DELETE FROM engage_meta_templates');
$queue = EngageTemplates::metaQueue();
$metaCalls = []; $metaReply = static fn (string $m, string $u, string $b): array => ['status' => 200, 'body' => '{"id":"1","status":"PENDING"}', 'error' => ''];
EngageChannels::$transport = static function (string $m, string $u, array $h, string $b) use (&$metaCalls, &$metaReply): array { $metaCalls[] = [$m, $u, $b]; return $metaReply($m, $u, $b); };
putenv('AV_KAPSO_API_KEY'); putenv('AV_KAPSO_WABA_ID');
$r0 = EngageTemplates::submitAllToMeta('tester ' . $sfx);
ck('bulk to Meta: refuses until Kapso is set up, and sends nothing', !$r0['ok'] && $r0['sent'] === 0 && !$metaCalls && str_contains($r0['errors'][array_key_first($r0['errors'])] ?? '', 'Kapso API key'));
putenv('AV_KAPSO_API_KEY=test-key'); putenv('AV_KAPSO_WABA_ID=12345');
$pdo->exec('DELETE FROM engage_meta_templates'); $metaCalls = [];
$r1 = EngageTemplates::submitAllToMeta('tester ' . $sfx);
$bodies = array_map(static fn ($c) => json_decode($c[2], true), $metaCalls);
$coiSent = array_values(array_filter($bodies, static fn ($bd) => ($bd['name'] ?? '') === EngageChannels::WA_COI_TEMPLATE));
ck('button template: it goes to Meta with a BUTTONS part', ($coiSent[0]['components'][1]['type'] ?? '') === 'BUTTONS' && ($coiSent[0]['components'][1]['buttons'][0]['text'] ?? '') === 'Claim my seat');
$allFormatted = true;
foreach ($bodies as $bd) { $tx = $bd['components'][0]['text'] ?? ''; $allFormatted = $allFormatted && !preg_match('/\{(?!\{)[a-z]|\[/', $tx) && (!str_contains($tx, '{{1}}') || !empty($bd['components'][0]['example']['body_text'][0])); }
ck('bulk to Meta: one press sends every template (the Studio\'s own first), each in Meta\'s format with samples', $r1['ok'] && $r1['sent'] === count($queue) && count($metaCalls) === count($queue) && $allFormatted
   && ($bodies[0]['name'] ?? '') === EngageChannels::WA_TEMPLATE && str_ends_with($metaCalls[0][1], '/12345/message_templates'));
ck('bulk to Meta: the list shows every one as waiting for Meta', count(array_filter(EngageTemplates::metaList(), static fn ($i) => $i['status'] === 'PENDING')) === count($queue));
ck('love template: while Meta reviews it, WhatsApp keeps sending with the first, approved template', EngageChannels::waTemplateName() === EngageChannels::WA_TEMPLATE_FIRST);
$pdo->prepare("UPDATE engage_meta_templates SET status = 'APPROVED' WHERE name = ?")->execute([EngageChannels::WA_TEMPLATE]);
ck('love template: once Meta approves it, WhatsApp sends with it', EngageChannels::waTemplateName() === EngageChannels::WA_TEMPLATE);
ck('love template: its wording carries the theme, and no religious words', str_contains(EngageChannels::WA_BODY, 'transcend into love') && !preg_match('/\b(amen|pray|blessed|god|lord)\b/i', EngageChannels::WA_BODY));
$pdo->prepare("UPDATE engage_meta_templates SET status = 'PENDING' WHERE name = ?")->execute([EngageChannels::WA_TEMPLATE]);
$metaCalls = [];
$r2 = EngageTemplates::submitAllToMeta('tester ' . $sfx);
ck('bulk to Meta: pressing it again sends nothing twice', $r2['sent'] === 0 && $r2['skipped'] === count($queue) && !$metaCalls);
$metaReply = static fn (string $m, string $u, string $b): array => $m === 'GET'
    ? ['status' => 200, 'body' => json_encode(['data' => [['name' => 'av_week_ahead', 'status' => 'REJECTED', 'rejected_reason' => 'INVALID_FORMAT'], ['name' => 'av_task_waiting', 'status' => 'APPROVED', 'rejected_reason' => 'NONE'], ['name' => 'someone_elses', 'status' => 'APPROVED']]]), 'error' => '']
    : ['status' => 200, 'body' => '{"status":"PENDING"}', 'error' => ''];
$rs = EngageTemplates::refreshMetaStatus('tester ' . $sfx);
$byName = array_column(EngageTemplates::metaList(), null, 'name');
ck('Meta\'s decisions: checking records approved and refused (with the reason), leaves the rest as they were, and ignores templates that are not ours', $rs['ok'] && $rs['updated'] === 2 && $byName['av_come_to_centre']['status'] === 'PENDING'
   && $byName['av_week_ahead']['status'] === 'REJECTED' && $byName['av_week_ahead']['reason'] === 'INVALID_FORMAT' && $byName['av_task_waiting']['status'] === 'APPROVED' && !isset($byName['someone_elses']));
$metaCalls = [];
$r3 = EngageTemplates::submitAllToMeta('tester ' . $sfx);
ck('bulk to Meta: a refused one is sent again; approved and waiting ones are not', $r3['sent'] === 1 && count($metaCalls) === 1 && str_contains($metaCalls[0][2], '"av_week_ahead"'));
$pdo->exec("UPDATE engage_meta_templates SET body_hash = 'old' WHERE name = 'av_come_to_centre'");
$byName = array_column(EngageTemplates::metaList(), null, 'name');
$metaCalls = [];
$r4 = EngageTemplates::submitAllToMeta('tester ' . $sfx);
ck('bulk to Meta: a template whose wording changed is flagged and sent again', $byName['av_come_to_centre']['changed'] && $r4['sent'] === 1 && str_contains($metaCalls[0][2] ?? '', '"av_come_to_centre"'));
$pdo->exec("UPDATE engage_meta_templates SET status = 'REJECTED' WHERE name IN ('av_welcome', 'av_feedback')");
$metaReply = static fn (string $m, string $u, string $b): array => str_contains($b, '"av_welcome"') ? ['status' => 400, 'body' => '{"error":{"message":"Name already exists"}}', 'error' => ''] : ['status' => 200, 'body' => '{"status":"PENDING"}', 'error' => ''];
$r5 = EngageTemplates::submitAllToMeta('tester ' . $sfx);
$byName = array_column(EngageTemplates::metaList(), null, 'name');
ck('bulk to Meta: one refused at sending does not stop the rest, and its reason is shown', !$r5['ok'] && $r5['failed'] === 1 && $r5['sent'] === 1 && $byName['av_welcome']['status'] === 'NOT_SENT' && str_contains($byName['av_welcome']['reason'], 'already exists') && $byName['av_feedback']['status'] === 'PENDING');
/* ADR 0168: Meta already has it in English: take Meta's own decision rather than "Not sent". */
$pdo->exec("UPDATE engage_meta_templates SET status = 'NOT_SENT' WHERE name IN ('av_circle_seat', 'av_welcome')");
$metaReply = static fn (string $m, string $u, string $b): array => $m === 'GET'
    ? ['status' => 200, 'body' => json_encode(['data' => [['name' => 'av_circle_seat', 'status' => 'APPROVED', 'rejected_reason' => 'NONE']]]), 'error' => '']
    : ['status' => 400, 'body' => '{"error":{"message":"Invalid parameter","error_user_msg":"There is already English content for this template. You can create a new template and try again."}}', 'error' => ''];
$r6 = EngageTemplates::submitAllToMeta('tester ' . $sfx);
$byName = array_column(EngageTemplates::metaList(), null, 'name');
ck('bulk to Meta: a template Meta already has is recorded with Meta\'s decision, not as not sent', $byName['av_circle_seat']['status'] === 'APPROVED' && !isset($r6['errors']['av_circle_seat']));
ck('bulk to Meta: one Meta says exists but does not list stays not sent, with the reason', $byName['av_welcome']['status'] === 'NOT_SENT' && str_contains($r6['errors']['av_welcome'] ?? '', 'already English'));
$metaCalls = [];
$rBad = EngageTemplates::submitAllToMeta('tester ' . $sfx, ['av_bad_' . $sfx => ['name' => 'av_bad_' . $sfx, 'label' => 'x', 'group' => 'x', 'category' => 'MARKETING', 'body' => 'Hi {first}, see you there.', 'samples' => []]]);
ck('bulk to Meta: refuses to send anything Meta would refuse, and says which', !$rBad['ok'] && $rBad['sent'] === 0 && !$metaCalls && str_contains($rBad['error'], 'av_bad_' . $sfx));
$audM = (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE action IN ('meta.submit_all','meta.status') AND detail LIKE " . $pdo->quote('tester ' . $sfx . '%'))->fetchColumn();
ck('bulk to Meta: every press is in the audit log', $audM === 8);
/* A host stops a request at about 30 seconds: each request sends what fits in the budget, says how many are left, and the next skips what was tried. */
$pdo->exec('DELETE FROM engage_meta_templates'); $metaCalls = [];
$metaReply = static function (string $m, string $u, string $b): array { usleep(30000); return ['status' => 200, 'body' => '{"status":"PENDING"}', 'error' => '']; };
$triedAll = []; $rounds = 0; $sentAll = 0;
do {
    $rb = EngageTemplates::submitAllToMeta('tester ' . $sfx, null, $triedAll, 0.05);
    $triedAll = array_merge($triedAll, $rb['tried']); $sentAll += $rb['sent']; $rounds++;
} while ($rb['left'] > 0 && $rb['tried'] && $rounds < 50);
$namesSent = array_map(static fn ($c) => json_decode($c[2], true)['name'] ?? '', $metaCalls);
ck('bulk to Meta: a slow Kapso is sent in several short requests, every template once, none left out', $rounds > 1 && $sentAll === count($queue)
   && count($namesSent) === count($queue) && count(array_unique($namesSent)) === count($queue) && $rb['left'] === 0);
$pdo->exec('DELETE FROM engage_meta_templates'); $metaCalls = [];
$rOne = EngageTemplates::submitAllToMeta('tester ' . $sfx, null, [], 0.0);
ck('bulk to Meta: even with no time left, each request sends one (so it always moves on) and counts the rest as left', count($rOne['tried']) === 1 && $rOne['sent'] === 1 && $rOne['left'] === count($queue) - 1);
$pdo->exec('DELETE FROM engage_meta_templates'); $metaCalls = [];
$metaReply = static fn (string $m, string $u, string $b): array => ['status' => 400, 'body' => '{"error":{"message":"Bad"}}', 'error' => ''];
$triedF = []; $roundsF = 0;
do { $rf = EngageTemplates::submitAllToMeta('tester ' . $sfx, null, $triedF, 0.0); $triedF = array_merge($triedF, $rf['tried']); $roundsF++; } while ($rf['left'] > 0 && $rf['tried'] && $roundsF < 50);
ck('bulk to Meta: refused ones are not tried again in the same press, so the rounds end', $roundsF === count($queue) && count($metaCalls) === count($queue));
/* Kapso's list holds at most 100 a page (docs: limit max 100); 250 was refused, so "Check" failed. */
$metaCalls = [];
$metaReply = static fn (string $m, string $u, string $b): array => !str_contains($u, 'after=')
    ? ['status' => 200, 'body' => json_encode(['data' => [['name' => 'av_task_waiting', 'status' => 'APPROVED']], 'paging' => ['cursors' => ['after' => 'C2'], 'next' => 'https://x/next']]), 'error' => '']
    : ['status' => 200, 'body' => json_encode(['data' => [['name' => 'av_week_ahead', 'status' => 'APPROVED']], 'paging' => ['cursors' => ['before' => 'C1']]]), 'error' => ''];
$rp = EngageChannels::templateStatuses();
ck('Meta\'s decisions: asks at most 100 a page and follows the pages', $rp['ok'] && count($metaCalls) === 2 && !array_filter($metaCalls, static fn ($c) => !str_contains($c[1], 'limit=100'))
   && str_contains($metaCalls[1][1], 'after=C2') && ($rp['list']['av_week_ahead']['status'] ?? '') === 'APPROVED' && ($rp['list']['av_task_waiting']['status'] ?? '') === 'APPROVED');
$metaReply = static fn (string $m, string $u, string $b): array => ['status' => 400, 'body' => '{"error":{"message":"Invalid limit"}}', 'error' => ''];
ck('Meta\'s decisions: a refusal says Kapso\'s reason, not only the code', str_contains(EngageChannels::templateStatuses()['error'], 'Invalid limit'));
$apiSrc = (string) file_get_contents(AV_ROOT . '/admin/api.php');
$engageCases = [];
foreach (['engage_meta_submit_all', 'engage_meta_status', 'engage_wa_template', 'engage_test'] as $cs) { $at = strpos($apiSrc, "case '$cs'"); $engageCases[$cs] = $at === false ? '' : substr($apiSrc, $at, (int) strpos($apiSrc, 'case ', $at + 6) - $at); }
ck('Studio: a template send, a check or a test message that failed answers 200 with its reasons (a host swaps a 502 for its own page)',
   !array_filter($engageCases, static fn ($src) => $src === '' || str_contains($src, ': 502)')));
EngageChannels::$transport = null; putenv('AV_KAPSO_API_KEY'); putenv('AV_KAPSO_WABA_ID');
$apiSrc = (string) file_get_contents(AV_ROOT . '/admin/api.php');
preg_match('/\$managementOnly = \[(.*?)\];/s', $apiSrc, $mo);
ck('bulk to Meta: admins only (it reaches Meta), and sending or checking needs a POST', str_contains($mo[1] ?? '', "'engage_meta_submit_all'") && str_contains($mo[1] ?? '', "'engage_meta_status'") && str_contains($mo[1] ?? '', "'engage_meta_list'")
   && preg_match("/case 'engage_meta_submit_all': \{\s*if \(\\\$method !== 'POST'\)/", $apiSrc) && preg_match("/case 'engage_meta_status': \{\s*if \(\\\$method !== 'POST'\)/", $apiSrc));
$adm = (string) file_get_contents(AV_ROOT . '/admin/index.php');
ck('Studio: the Meta panel is admin-only, with verb + object buttons', str_contains($adm, '<div data-admin-only class="eng-meta">') && str_contains($adm, '>Send all templates to Meta</button>') && str_contains($adm, '>Check Meta’s decisions</button>'));

/* Built-in templates nobody has edited follow the current wording; a staff edit is kept. */
$pdo->exec("UPDATE engage_templates SET sms_body = 'old wording' WHERE tkey = 'meeting_today'");
$pdo->exec("UPDATE engage_templates SET sms_body = 'staff wording', updated_by = 'staff@x' WHERE tkey = 'event_invite'");
EngageTemplates::seed();
$sm = $pdo->query("SELECT tkey, sms_body FROM engage_templates WHERE tkey IN ('meeting_today','event_invite')")->fetchAll(PDO::FETCH_KEY_PAIR);
ck('seed: an unedited built-in gets the current wording; one staff edited keeps theirs', $sm['meeting_today'] === EngageTemplates::DEFAULTS['Meetings and events']['meeting_today']['sms'] && $sm['event_invite'] === 'staff wording');
$pdo->exec("UPDATE engage_templates SET sms_body = " . $pdo->quote(EngageTemplates::DEFAULTS['Meetings and events']['event_invite']['sms']) . ", updated_by = 'seed' WHERE tkey = 'event_invite'");

/* The Studio page is served before sign-in and without lib/bootstrap.php: templates come through the API only. */
$studioSrc = (string) file_get_contents(AV_ROOT . '/admin/index.php');
$apiSrc = (string) file_get_contents(AV_ROOT . '/admin/api.php');
$appSrc = (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('studio: the page never renders the templates itself (it is served before sign-in)', !str_contains($studioSrc, 'EngageTemplates::') && str_contains($studioSrc, '<script type="application/json" id="engBcTplData">{}</script>'));
ck('studio: the template list is an API action for the same staff who save templates, loaded with the section', str_contains($apiSrc, "'engage_tpl_list', 'engage_tpl_save', 'engage_tpl_retire',")
    && str_contains($apiSrc, "case 'engage_tpl_list':") && str_contains($appSrc, "api('engage_tpl_list')"));
ck('studio: retiring and updating a template ask through the kit, not the browser', !preg_match('/(?<![.\w])confirm\(/', $appSrc) && str_contains($appSrc, "'Retire the template'") && str_contains($appSrc, "'Update the template'"));
