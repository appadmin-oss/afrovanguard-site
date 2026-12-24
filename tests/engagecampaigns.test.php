<?php
/**
 * tests/engagecampaigns.test.php — a campaign drafted whole by AI (lib/EngageCampaigns.php, ADR 0123):
 *   · the AI is given the list as it is (size, engagement mix) and only real facts;
 *   · every message it writes is checked as a member would read it, or the draft is asked for again;
 *   · the draft becomes ordinary broadcasts, all or nothing, on the days asked;
 *   · nothing goes until a second person approves; the writer cannot; stopping stops what is unsent;
 *   · approved, it sends through the broadcast machinery like any broadcast.
 * Run via tests/run.php (provides ck()). No network: the AI and transports are replaced.
 */
declare(strict_types=1);

$sfx = bin2hex(random_bytes(3));
$db = Database::pdo();
Engage::ensure(); EngageLevels::ensure(); EngageLists::ensure(); EngageCampaigns::ensure();
foreach (['engage_sends', 'engage_broadcasts', 'engage_campaigns', 'engage_lists'] as $t) $db->exec("DELETE FROM $t");
Database::metaSet('engage_onboarding_from', '2099-01-01');
foreach (['AV_ENGAGE_AI', 'AV_ENGAGE_QUIET', 'AV_ENGAGE_DELIVERY'] as $k) putenv($k);
Engage::$now = (new DateTimeImmutable('2026-12-15 10:00:00', new DateTimeZone('UTC')))->getTimestamp();   // Tuesday, 11:00 Lagos

$mk = static function (string $name) use ($db, $sfx): int {
    $db->prepare("INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, 'x', 'member', 'active')")->execute([$name, strtolower(strtok($name, ' ')) . '.cp' . $sfx . '@av.test']);
    $id = (int) $db->lastInsertId();
    MemberRoster::ensure();
    $db->prepare('INSERT INTO member_profiles (user_id, joined_on, centre) VALUES (?, ?, ?)')->execute([$id, '2026-03-01', 'Alimosho']);
    Prefs::set($id, 'tz', 'Africa/Lagos');
    return $id;
};
$ada = $mk('Ada Okafor'); $bola = $mk('Bola Ade'); $chi = $mk('Chi Eze');
Engage::$only = [$ada, $bola, $chi];
$w = 'writer.' . $sfx . '@av.test'; $ap = 'approver.' . $sfx . '@av.test';
$lid = (int) EngageLists::save(0, ['name' => 'Quiet since March ' . $sfx, 'description' => 'Members who stopped opening messages', 'include' => [$ada, $bola, $chi]], $w)['list']['id'];

$msg = static fn(int $i, array $o = []): array => $o + ['title' => "Week $i at Afrovanguard", 'cta' => 'Open your portal',
    'body' => "Dear {first},\n\nIt is good to have you with us. This week the Alimosho centre meets on Saturday morning, and your portal shows the projects looking for one more pair of hands.\n\nPick one small thing and do it this week.",
    'sms' => '{first}, the Alimosho centre meets on Saturday. Your portal shows where one more pair of hands would help.'];
$plan = static fn(array $msgs): string => json_encode(['name' => 'Back with us', 'approach' => 'Four weekly notes, each with one easy step.', 'messages' => $msgs]);
$prompts = [];
$answers = [];
EngageAi::$complete = static function (string $job, string $prompt, array $o) use (&$prompts, &$answers): array {
    $prompts[] = $prompt;
    return ['ok' => true, 'error' => null, 'text' => array_shift($answers) ?? ''];
};
$good = [$msg(1), $msg(2), $msg(3), $msg(4)];
$in = ['goal' => '', 'list_id' => $lid, 'messages' => 4, 'every_days' => 7, 'starts_on' => '2026-12-21', 'send_at' => '10:00', 'channels' => ['portal']];
$count = static fn(): int => (int) $db->query('SELECT COUNT(*) FROM engage_campaigns')->fetchColumn() + (int) $db->query('SELECT COUNT(*) FROM engage_broadcasts')->fetchColumn();

/* ── Refusals before any AI call ── */
$answers = [$plan($good)];
ck('camp: a list is needed', !EngageCampaigns::draft(['list_id' => 999999] + $in, $w)['ok']);
ck('camp: 2 to 8 messages', !EngageCampaigns::draft(['messages' => 1] + $in, $w)['ok'] && !EngageCampaigns::draft(['messages' => 9] + $in, $w)['ok']);
ck('camp: the first day must be after today (time to approve)', !EngageCampaigns::draft(['starts_on' => '2026-12-15'] + $in, $w)['ok'] && !EngageCampaigns::draft(['starts_on' => 'soon'] + $in, $w)['ok']);
ck('camp: a real time', !EngageCampaigns::draft(['send_at' => '25:00'] + $in, $w)['ok']);
putenv('AV_ENGAGE_AI=off');
ck('camp: AI off says where to turn it on', str_contains((string) (EngageCampaigns::draft($in, $w)['error'] ?? ''), 'System → Member messages'));
putenv('AV_ENGAGE_AI');
ck('camp: …and none of those asked the AI or saved anything', $prompts === [] && $count() === 0);

/* ── Drafted whole ── */
$answers = [$plan($good)];
$r = EngageCampaigns::draft($in, $w);
$c = $r['campaign'] ?? [];
ck('camp: drafted whole: name, approach and every message', !empty($r['ok']) && $c['name'] === 'Back with us' && count($c['messages']) === 4 && $c['status'] === 'draft');
ck('camp: …each a draft broadcast to the list, on the days asked, 7 days apart',
    array_column($c['messages'], 'send_on') === ['2026-12-21', '2026-12-28', '2027-01-04', '2027-01-11']
    && !array_diff(array_column($c['messages'], 'status'), ['draft']) && !array_diff(array_column($c['messages'], 'list_id'), [$lid]));
ck('camp: …with its heading, text, SMS, button and the portal link', $c['messages'][0]['sms_body'] !== '' && $c['messages'][0]['cta'] === 'Open your portal' && $c['messages'][0]['url'] === '{portal}');
$p = $prompts[0] ?? '';
ck('camp: the AI is told who it is for, as the list is now', str_contains($p, 'Quiet since March') && str_contains($p, '3 people'));
ck('camp: …with no goal, the goal is to bring quiet members back', str_contains($p, 'Bring members who have gone quiet back'));
ck('camp: …and is told to invent no event, date or number', str_contains($p, 'never invent') || str_contains($p, 'Do not mention any event'));
ck('camp: the draft is in the audit log', (int) $db->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'campaign.draft' AND target = '" . $c['id'] . "'")->fetchColumn() === 1);

/* ── What the AI writes is checked ── */
$before = $count(); $prompts = [];
$answers = [$plan([$msg(1), $msg(2, ['body' => $msg(2)['body'] . ' It is a pivotal moment for you.']), $msg(3), $msg(4)]), $plan($good)];
$r = EngageCampaigns::draft($in, $w);
ck('camp: a message that breaks the house rules is refused, and the draft asked for again', !empty($r['ok']) && count($prompts) === 2 && str_contains($prompts[1], 'Your last draft was refused: message 2'));
$prompts = [];
$answers = [$plan([$msg(1, ['body' => 'Dear {first}, see https://example.com now for more information about the centre and what it is doing.'])] + $good), $plan(array_slice($good, 0, 3))];
$before = $count();
$r = EngageCampaigns::draft($in, $w);
ck('camp: two bad drafts: refused with the reason, nothing saved', empty($r['ok']) && str_contains($r['error'], 'did not pass the checks twice') && $count() === $before);
$answers = ['{"name":"x"}', 'not json'];
ck('camp: an answer that is not the plan is refused', empty(EngageCampaigns::draft($in, $w)['ok']) && $count() === $before);
$answers = [$plan([$msg(1), $msg(2), $msg(3), $msg(4, ['body' => $msg(4)['body'] . ' Ask [your coordinator] about it.'])])];
ck('camp: words in square brackets (left for someone to fill in) are refused', empty(EngageCampaigns::draft($in, $w)['ok']) && $count() === $before);
/* The database fails on the fourth message: nothing of the campaign is left behind. */
$db->exec("CREATE TEMP TRIGGER camp_fail BEFORE INSERT ON engage_broadcasts WHEN NEW.title = 'Week 4 at Afrovanguard' BEGIN SELECT RAISE(ABORT, 'disk full'); END");
$answers = [$plan($good)];
$r = EngageCampaigns::draft($in, $w);
$db->exec('DROP TRIGGER camp_fail');
ck('camp: all or nothing: a save that fails on message 4 leaves no campaign and no broadcasts', empty($r['ok']) && str_contains($r['error'], 'could not be saved') && $count() === $before);
EngageAi::$complete = static fn(string $j, string $p, array $o): array => ['ok' => false, 'text' => '', 'error' => 'Groq: The model `llama-3.3-70b-versatile` has been decommissioned'];
ck('camp: an AI that fails says why', str_contains((string) (EngageCampaigns::draft($in, $w)['error'] ?? ''), 'decommissioned') && $count() === $before);

/* ── Two people ── */
$id = (int) $c['id'];
ck('camp: the person who drafted it cannot approve it', str_contains((string) (EngageCampaigns::approve($id, $w)['error'] ?? ''), 'Someone other than'));
ck('camp: …so nothing is approved', !array_diff(array_column(EngageCampaigns::get($id)['messages'], 'status'), ['draft']));
$r = EngageCampaigns::approve($id, $ap);
ck('camp: a second person approves every message at once', !empty($r['ok']) && $r['campaign']['status'] === 'approved' && !array_diff(array_column($r['campaign']['messages'], 'status'), ['approved'])
    && !array_diff(array_column($r['campaign']['messages'], 'approved_by'), [$ap]));
ck('camp: approving twice is refused', empty(EngageCampaigns::approve($id, $ap)['ok']));
$m2 = $r['campaign']['messages'][1];
EngageBroadcasts::save((int) $m2['id'], ['title' => $m2['title'] . ' (edited)', 'body' => $m2['body'], 'sms_body' => $m2['sms_body'], 'cta' => $m2['cta'], 'url' => '{portal}',
    'list_id' => $lid, 'channels' => ['portal'], 'send_on' => $m2['send_on'], 'send_at' => '10:00', 'personalise' => 1], $w);
$g = EngageCampaigns::get($id);
ck('camp: a message edited after approval waits for approval again, and the campaign says so', $g['waiting'] === 1 && $g['messages'][1]['status'] === 'draft');
ck('camp: …and a second person can approve just that one', !empty(EngageCampaigns::approve($id, $ap)['ok']) && EngageCampaigns::get($id)['waiting'] === 0);
ck('camp: approval is in the audit log', (int) $db->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'campaign.approve' AND target = '$id'")->fetchColumn() === 2);

/* ── It sends like a broadcast ── */
Engage::$now = (new DateTimeImmutable('2026-12-21 09:30:00', new DateTimeZone('UTC')))->getTimestamp();   // 10:30 Lagos, the first day
Engage::cronTick();
$first = (int) $g['messages'][0]['id'];
$n = (int) $db->query("SELECT COUNT(DISTINCT user_id) FROM engage_sends WHERE kind = 'bcast' AND ref = '$first'")->fetchColumn();
ck('camp: on its day the first message goes to everyone on the list', $n === 3);
ck('camp: …and only the first: the others wait for their days', (int) $db->query("SELECT COUNT(*) FROM engage_sends WHERE kind = 'bcast' AND ref <> '$first'")->fetchColumn() === 0);
Engage::cronTick();
ck('camp: …once each, however often the cron runs', (int) $db->query("SELECT COUNT(DISTINCT user_id) FROM engage_sends WHERE kind = 'bcast' AND ref = '$first'")->fetchColumn() === 3
    && (int) $db->query("SELECT COUNT(*) FROM engage_sends WHERE kind = 'bcast' AND ref = '$first'")->fetchColumn() === 3);

/* ── Stopping ── */
$r = EngageCampaigns::cancel($id, $ap);
$st = array_column($r['campaign']['messages'], 'status');
ck('camp: stopping stops every message not yet sent', !empty($r['ok']) && $r['campaign']['status'] === 'cancelled' && count(array_filter($st, static fn($s) => $s === 'cancelled')) >= 3);
ck('camp: …and cannot be approved again', empty(EngageCampaigns::approve($id, $ap)['ok']) && empty(EngageCampaigns::cancel($id, $ap)['ok']));

/* ── The admin API ── */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('camp api: the actions sit with the broadcast actions (editor and up, CSRF on every POST)', str_contains($api, "'engage_camp_draft', 'engage_camp_approve', 'engage_camp_cancel',") && str_contains($api, 'if (!av_admin_bearer_ok()) av_csrf_require();'));
ck('camp api: drafting is rate-limited with the other AI help', (bool) preg_match("~case 'engage_camp_draft': \{\s*if \(\\\$method !== 'POST'\)[^\n]*\n\s*if \(!av_rate_ok\('engage_ai_'~", $api));

EngageAi::$complete = null; Engage::$only = null; Engage::$now = null;
foreach (['engage_sends', 'engage_broadcasts', 'engage_campaigns', 'engage_lists'] as $t) $db->exec("DELETE FROM $t");
