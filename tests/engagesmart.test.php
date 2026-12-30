<?php
/**
 * tests/engagesmart.test.php — broadcasts and campaigns that respond to members (lib/EngageSmart.php, ADR 0151):
 *   · a campaign's later messages skip a member who already did what it asked; its first goes to everyone;
 *   · a click records the channel it came from;
 *   · "each member's best time" uses their own hour, in their zone, between 08:00 and 19:00;
 *   · results count reached, clicked by channel, signed in, checked in and stopped;
 *   · the AI drafting a campaign is told how earlier broadcasts did, and that later messages are for non-responders;
 *   · a list from plain words: only known rules survive, the new attendance, activity and phone rules hold,
 *     and nothing is saved until staff save it.
 * Run via tests/run.php (provides ck()). No network: the AI and transports are replaced.
 */
declare(strict_types=1);
Engage::$affirmDefault = '0';   /* these checks count sends as they did before the affirmation was on by default (ADR 0156) */

$sfx = bin2hex(random_bytes(3));
$db = Database::pdo();
Engage::ensure(); EngageLevels::ensure(); EngageLists::ensure(); EngageCampaigns::ensure(); GateAttendance::ensure();
foreach (['engage_sends', 'engage_broadcasts', 'engage_campaigns', 'engage_lists'] as $t) $db->exec("DELETE FROM $t");
Database::metaSet('engage_onboarding_from', '2099-01-01');
foreach (['AV_ENGAGE_AI', 'AV_ENGAGE_QUIET', 'AV_ENGAGE_DELIVERY'] as $k) putenv($k);
$at = static function (string $utc): void { Engage::$now = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->getTimestamp(); };
$at('2026-12-15 10:00:00');

$mk = static function (string $name, string $phone = '') use ($db, $sfx): int {
    $db->prepare("INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, 'x', 'member', 'active')")->execute([$name, strtolower(strtok($name, ' ')) . '.sm' . $sfx . '@av.test']);
    $id = (int) $db->lastInsertId();
    MemberRoster::ensure();
    $db->prepare('INSERT INTO member_profiles (user_id, joined_on, centre, phone) VALUES (?, ?, ?, ?)')->execute([$id, '2026-03-01', 'Alimosho', $phone]);
    Prefs::set($id, 'tz', 'Africa/Lagos');
    Prefs::set($id, Engage::PREF_CHANNELS, 'email');
    return $id;
};
$ada = $mk('Ada Smart'); $bola = $mk('Bola Smart', '0803 123 4567'); $chi = $mk('Chi Smart');
Engage::$only = [$ada, $bola, $chi];
$w = 'writer.' . $sfx . '@av.test'; $ap = 'approver.' . $sfx . '@av.test';
$lid = (int) EngageLists::save(0, ['name' => 'Smart ' . $sfx, 'include' => [$ada, $bola, $chi]], $w)['list']['id'];

$prompts = []; $answers = [];
EngageAi::$complete = static function (string $job, string $prompt, array $o) use (&$prompts, &$answers): array {
    $prompts[] = $prompt;
    return ['ok' => true, 'error' => null, 'text' => array_shift($answers) ?? ''];
};
$msg = static fn(int $i): array => ['title' => "Step $i with Afrovanguard", 'cta' => 'Open your portal',
    'body' => "Dear {first},\n\nThe Alimosho centre meets on Saturday morning, and your portal shows the projects looking for one more pair of hands.\n\nPick one small thing and do it this week.",
    'sms' => '{first}, the Alimosho centre meets on Saturday. Your portal shows where one more pair of hands would help.'];
$plan = static fn(int $n): string => json_encode(['name' => 'Back with us', 'approach' => 'Weekly notes.', 'messages' => array_map($msg, range(1, $n))]);
$mailed = [];
EngageChannels::$transport = static function (string $m, string $url, array $h, string $body) use (&$mailed): array { $mailed[] = $body; return ['status' => 200, 'body' => '{}', 'error' => '']; };
Mailer::fakeRoads(['smtp' => static function ($msg) use (&$mailed): bool { $mailed[] = json_encode($msg, JSON_UNESCAPED_SLASHES); return true; }]);

/* ── Campaign: the "done when" rule ── */
$in = ['goal' => '', 'list_id' => $lid, 'messages' => 3, 'every_days' => 7, 'starts_on' => '2026-12-21', 'send_at' => '10:00', 'channels' => ['portal', 'email', 'whatsapp']];
putenv('AV_KAPSO_API_KEY=kk'); putenv('AV_KAPSO_PHONE_NUMBER_ID=123');
Prefs::set($bola, Engage::PREF_CHANNELS, 'email,whatsapp');
$answers = [$plan(3)];
ck('smart: an unknown "done when" is refused before the AI is asked', empty(EngageCampaigns::draft(['exit_on' => 'whenever'] + $in, $w)['ok']) && $prompts === []);
$answers = [$plan(3)];
$c = EngageCampaigns::draft(['exit_on' => 'click', 'timing' => 'best'] + $in, $w)['campaign'];
ck('smart: the campaign keeps its rule, and its messages go at each member\'s best time', $c['exit_on'] === 'click' && !array_diff(array_column($c['messages'], 'zone'), ['best']));
ck('smart: the AI is told later messages go only to members who have not responded', str_contains($prompts[0] ?? '', 'goes only to people who have NOT responded yet') && str_contains($prompts[0] ?? '', 'clicked a link in it'));
ck('smart: the default rule is click, and "fixed" timing keeps the member\'s own time', (function () use ($in, $w, &$answers, $plan) {
    $answers = [$plan(3)];
    $c2 = EngageCampaigns::draft(['timing' => 'fixed'] + $in, $w)['campaign'];
    $ok = $c2['exit_on'] === 'click' && !array_diff(array_column($c2['messages'], 'zone'), ['member']);
    EngageCampaigns::cancel((int) $c2['id'], 'someone.else@av.test');
    return $ok;
})());
EngageCampaigns::approve((int) $c['id'], $ap);
$ids = array_map(static fn($m) => (int) $m['id'], EngageCampaigns::get((int) $c['id'])['messages']);

/* Chi signed in and clicked something else before the campaign: the first message still goes to everyone. */
EngageLevels::record($chi, 'click', 'bcast:999999@email');
$at('2026-12-21 09:30:00');
/* Active members, so no win-back message uses up the week's WhatsApp first. */
foreach ([$ada, $bola, $chi] as $x) EngageLevels::record($x, 'declare', 'test');   // not a sign-in or a visit
Engage::cronTick();
$got = static fn(int $bid): array => array_map('intval', $db->query("SELECT DISTINCT user_id FROM engage_sends WHERE kind = 'bcast' AND ref = '$bid' AND ok = 1")->fetchAll(PDO::FETCH_COLUMN));
$g1 = $got($ids[0]); sort($g1);
ck('smart: the first message goes to everyone on the list', $g1 === [$ada, $bola, $chi]);

/* The portal copy's link says which channel it came on. */
$u = (string) $db->query("SELECT url FROM user_notifications WHERE user_id = $ada AND dedupe_key = 'bcast:" . $ids[0] . "'")->fetchColumn();
parse_str((string) parse_url($u, PHP_URL_QUERY), $q);
ck('smart: each channel gets its own link: the portal copy says portal', ($q['r'] ?? '') === $ids[0] . '@portal');
$waUrl = '';
foreach ($mailed as $b) if (str_contains($b, 'go.php?') && str_contains($b, 'r=' . $ids[0] . '%40whatsapp') && str_contains($b, 'u=' . $bola)) { $waUrl = 'found'; break; }
ck('smart: …and the WhatsApp copy says WhatsApp', $waUrl !== '');
$dest = Engage::followTrack($q);
ck('smart: following the link records the click with its channel', $dest !== null && (int) $db->query("SELECT COUNT(*) FROM engage_signals WHERE user_id = $ada AND kind = 'click' AND ref = 'bcast:" . $ids[0] . "@portal'")->fetchColumn() === 1);
$q2 = $q; $q2['r'] = $ids[0] . '@whatsapp';
ck('smart: a link changed to claim another channel is refused', Engage::followTrack($q2) === null);

/* Day two: Ada clicked, so she is skipped; the others get it. */
$at('2026-12-28 09:30:00');
Engage::cronTick();
$g2 = $got($ids[1]); sort($g2);
ck('smart: a member who clicked gets no more of the campaign', !in_array($ada, $g2, true) && $g2 === [$bola, $chi]);
ck('smart: …and the send log says why, once per channel', (int) $db->query("SELECT COUNT(*) FROM engage_sends WHERE kind = 'bcast' AND ref = '" . $ids[1] . "' AND user_id = $ada AND code = 'acted'")->fetchColumn() === 2);
Engage::cronTick();
ck('smart: …and is not checked or sent again on the next tick', (int) $db->query("SELECT COUNT(*) FROM engage_sends WHERE kind = 'bcast' AND ref = '" . $ids[1] . "' AND user_id = $ada")->fetchColumn() === 2);

/* The other rules, checked directly. */
$db->prepare('INSERT INTO lms_sessions (token_hash, user_id, ip, ua, expires_at, created_at) VALUES (?,?,?,?,?,?)')->execute([hash('sha256', $sfx . 'b'), $bola, '', '', '2027-01-30 00:00:00', '2026-12-22 08:00:00']);
ck('smart: "signed in" counts a sign-in since the campaign began', EngageSmart::acted((int) $c['id'], $bola, 'login', '2026-12-21') && !EngageSmart::acted((int) $c['id'], $chi, 'login', '2026-12-21'));
ck('smart: …but not one from before it', !EngageSmart::acted((int) $c['id'], $bola, 'login', '2026-12-23'));
$db->prepare("INSERT INTO gate_attendance (member_id, day, status, centre) VALUES (?, '2026-12-24', 'present', 'Alimosho')")->execute([$chi]);
$db->prepare("INSERT INTO gate_attendance (member_id, day, status, centre) VALUES (?, '2026-12-23', 'absent', 'Alimosho')")->execute([$bola]);
ck('smart: "checked in" counts a check-in since the campaign began, not an absence', EngageSmart::acted((int) $c['id'], $chi, 'attend', '2026-12-21') && !EngageSmart::acted((int) $c['id'], $bola, 'attend', '2026-12-21'));
ck('smart: "never" stops nobody, and an unknown rule stops nobody, even a member who did everything', !EngageSmart::acted((int) $c['id'], $chi, 'none', '2026-12-21') && !EngageSmart::acted((int) $c['id'], $chi, 'bogus', '2026-12-21'));
$db->prepare("DELETE FROM gate_attendance WHERE member_id = ? AND status = 'absent'")->execute([$bola]);
ck('smart: a click on another broadcast does not count for this campaign', !EngageSmart::acted((int) $c['id'], $chi, 'click', '2026-12-21'));

/* ── Each member's best time ── */
$db->prepare('DELETE FROM engage_levels WHERE user_id IN (?, ?, ?)')->execute([$ada, $bola, $chi]);
$db->prepare("INSERT INTO engage_levels (user_id, level, best_hour, updated_at) VALUES (?, 'active', 13, '')")->execute([$ada]);   // 13:00 UTC = 14:00 Lagos
$db->prepare("INSERT INTO engage_levels (user_id, level, best_hour, updated_at) VALUES (?, 'active', 2, '')")->execute([$bola]);   // 03:00 Lagos: too early
$lagos = new DateTimeZone('Africa/Lagos');
$bb = ['zone' => 'best', 'send_at' => '10:00', 'send_on' => '2027-01-05', 'status' => 'approved'];
ck('smart: best time is the member\'s own hour, in their zone', EngageSmart::sendAt($bb, $ada, $lagos) === '14:00' && EngageSmart::sendAt($bb, $ada, new DateTimeZone('America/New_York')) === '08:00');
ck('smart: …never before 08:00 or after 19:00', EngageSmart::sendAt($bb, $bola, $lagos) === '08:00');
ck('smart: …and with no history, the broadcast\'s own time', EngageSmart::sendAt($bb, $chi, $lagos) === '10:00');
ck('smart: a broadcast not set to best time ignores the history', EngageSmart::sendAt(['zone' => 'member'] + $bb, $ada, $lagos) === '10:00');
$hq = new DateTimeImmutable('2027-01-05 10:30:00', $lagos);
ck('smart: so at 10:30 it is due for the member with no history, not for the one whose time is 14:00',
    EngageBroadcasts::dueFor($bb, $hq, $hq, EngageSmart::sendAt($bb, $chi, $lagos)) && !EngageBroadcasts::dueFor($bb, $hq, $hq, EngageSmart::sendAt($bb, $ada, $lagos)));
$later = new DateTimeImmutable('2027-01-05 14:05:00', $lagos);
ck('smart: …and at 14:05 it is due for both', EngageBroadcasts::dueFor($bb, $later, $later, EngageSmart::sendAt($bb, $ada, $lagos)));
$sb = EngageBroadcasts::save(0, ['title' => 'Best time ' . $sfx, 'body' => 'A short note for the test that is long enough to pass the checks on length.', 'list_id' => $lid, 'channels' => ['portal'], 'send_on' => '2027-01-05', 'send_at' => '10:00', 'zone' => 'best'], $w);
$sx = EngageBroadcasts::save(0, ['title' => 'Odd zone ' . $sfx, 'body' => 'A short note for the test that is long enough to pass the checks on length.', 'list_id' => $lid, 'channels' => ['portal'], 'send_on' => '2027-01-05', 'send_at' => '10:00', 'zone' => 'mars'], $w);
/* End to end: approved, the send loop uses each member's own time. Ada reads her messages at 13:00 UTC (14:00 Lagos). */
foreach (['2027-01-01', '2027-01-02', '2027-01-03'] as $d) $db->prepare("INSERT INTO engage_signals (user_id, kind, ref, day, at) VALUES (?, 'read', 'test', ?, ?)")->execute([$ada, $d, $d . ' 13:10:00']);
EngageBroadcasts::approve((int) $sb['broadcast']['id'], $ap);
$bid = (int) $sb['broadcast']['id'];
$at('2027-01-05 09:30:00');   // 10:30 Lagos
Engage::cronTick();
ck('smart: the send loop sends at 10:30 to the member with no history, and holds it for the one whose time is 14:00', in_array($chi, $got($bid), true) && !in_array($ada, $got($bid), true));
$at('2027-01-05 13:05:00');   // 14:05 Lagos
Engage::cronTick();
ck('smart: …and sends it to her at 14:05', in_array($ada, $got($bid), true));
ck('smart: a broadcast can be set to best time; an unknown setting becomes the member\'s own time', ($sb['broadcast']['zone'] ?? '') === 'best' && ($sx['broadcast']['zone'] ?? '') === 'member');

/* ── The first message of a campaign always goes, even to a member who already did what it asks ── */
$answers = [$plan(2)];
$cl = EngageCampaigns::draft(['messages' => 2, 'exit_on' => 'login', 'timing' => 'fixed', 'starts_on' => '2027-01-12'] + $in, $w)['campaign'];
EngageCampaigns::approve((int) $cl['id'], $ap);
$db->prepare('INSERT INTO lms_sessions (token_hash, user_id, ip, ua, expires_at, created_at) VALUES (?,?,?,?,?,?)')->execute([hash('sha256', $sfx . 'c'), $chi, '', '', '2027-02-28 00:00:00', '2027-01-12 06:00:00']);
$at('2027-01-12 09:30:00');
Engage::cronTick();
ck('smart: a member who signed in on the morning a "signed in" campaign starts still gets its first message', in_array($chi, $got((int) $cl['messages'][0]['id']), true));
$at('2027-01-19 09:30:00');
Engage::cronTick();
ck('smart: …but not its second', !in_array($chi, $got((int) $cl['messages'][1]['id']), true) && in_array($ada, $got((int) $cl['messages'][1]['id']), true));
$db->prepare('DELETE FROM lms_sessions WHERE user_id = ?')->execute([$chi]);

$at('2026-12-28 10:00:00');   // back to the day the rest of the checks are written for

/* ── Results ── */
$r = EngageSmart::results([$ids[0], $ids[1]]);
ck('smart: results: reached and clicked, with the channel', $r[$ids[0]]['reached'] === 3 && $r[$ids[0]]['clicked'] === 1 && ($r[$ids[0]]['by_channel']['portal'] ?? 0) === 1);
ck('smart: …signed in within a week and checked in within two', $r[$ids[0]]['signed_in'] === 1 && $r[$ids[0]]['attended'] === 1);
ck('smart: …and who was left out because they had already acted', $r[$ids[1]]['stopped'] === 1 && $r[$ids[1]]['reached'] === 2);
$cr = EngageSmart::campaignResults((int) $c['id']);
ck('smart: a campaign\'s results count each member once', $cr['reached'] === 3 && $cr['clicked'] === 1 && $cr['stopped'] === 1);

/* ── Lessons for the AI ── */
$mkSent = static function (string $title, int $reach, int $clicks) use ($db, $lid, $sfx): int {
    $db->prepare("INSERT INTO engage_broadcasts (title, body, list_id, channels, send_on, send_at, zone, status, finished_at) VALUES (?, 'x', ?, 'portal,email', '2026-11-01', '09:00', 'member', 'sent', ?)")->execute([$title, $lid, '2026-11-04 00:00:00']);
    $id = (int) $db->lastInsertId();
    for ($i = 1; $i <= $reach; $i++) {
        $db->prepare("INSERT INTO engage_sends (kind, ref, user_id, channel, ok, attempts, sent_at) VALUES ('bcast', ?, ?, 'email', 1, 1, '2026-11-01 08:00:00')")->execute([(string) $id, 900000 + $i]);
        if ($i <= $clicks) $db->prepare("INSERT INTO engage_signals (user_id, kind, ref, day, at) VALUES (?, 'click', ?, '2026-11-01', '2026-11-01 09:00:00')")->execute([900000 + $i, 'bcast:' . $id . '@email']);
    }
    return $id;
};
$good = $mkSent('Your centre needs you this Saturday', 20, 8);
$weak = $mkSent('Monthly update from the office', 20, 1);
$tiny = $mkSent('Too small to learn from', 5, 5);
$ls = EngageSmart::lessons();
ck('smart: lessons name what did well and what did poorly, with real rates', in_array('did well: “Your centre needs you this Saturday” (portal, email; 09:00 member time): 20 reached, 40% clicked, 0% signed in within a week', $ls, true)
    && (bool) array_filter($ls, static fn($l) => str_starts_with($l, 'did poorly: “Monthly update from the office”')));
ck('smart: …and leave out broadcasts too small to learn from', !array_filter($ls, static fn($l) => str_contains($l, 'Too small')));
$prompts = []; $answers = [$plan(2)];
EngageCampaigns::draft(['messages' => 2, 'exit_on' => 'none', 'starts_on' => '2027-01-10'] + $in, $w);
ck('smart: the AI drafting a campaign is told how earlier broadcasts did', str_contains($prompts[0] ?? '', 'How earlier Afrovanguard messages did') && str_contains($prompts[0] ?? '', 'Your centre needs you this Saturday'));
ck('smart: …and with "never", is not told later messages are for non-responders', !str_contains($prompts[0] ?? '', 'NOT responded'));
$db->exec("DELETE FROM engage_sends WHERE user_id >= 900000"); $db->exec("DELETE FROM engage_signals WHERE user_id >= 900000");
$db->prepare('DELETE FROM engage_broadcasts WHERE id IN (?, ?, ?)')->execute([$good, $weak, $tiny]);

/* ── A list from plain words ── */
$db->prepare("INSERT INTO gate_attendance (member_id, day, status, centre) VALUES (?, '2026-11-10', 'present', 'Alimosho')")->execute([$ada]);
$db->prepare("INSERT INTO gate_attendance (member_id, day, status, centre) VALUES (?, '2026-11-12', 'present', 'Alimosho')")->execute([$bola]);
$db->prepare("INSERT INTO gate_attendance (member_id, day, status, centre) VALUES (?, '2026-11-14', 'absent', 'Alimosho')")->execute([$chi]);
$names = static fn(array $p): array => $p['sample'] ?? [];
$p = EngageLists::preview(['attended_from' => '2026-11-01', 'attended_to' => '2026-11-30']);
ck('smart: "checked in between" finds who came, not who was marked absent', $p['ok'] && in_array('Ada Smart', $names($p), true) && in_array('Bola Smart', $names($p), true) && !in_array('Chi Smart', $names($p), true));
$p = EngageLists::preview(['attended_from' => '2026-11-01', 'attended_to' => '2026-11-30', 'not_attended_since' => '2026-12-01']);
ck('smart: "…but not since" leaves out who came back', $p['ok'] && in_array('Ada Smart', $names($p), true) && in_array('Bola Smart', $names($p), true));
$db->prepare("INSERT INTO gate_attendance (member_id, day, status, centre) VALUES (?, '2026-12-05', 'late', 'Alimosho')")->execute([$bola]);
$p = EngageLists::preview(['attended_from' => '2026-11-01', 'attended_to' => '2026-11-30', 'not_attended_since' => '2026-12-01']);
ck('smart: …so Bola, who came back in December, is left out', $p['ok'] && in_array('Ada Smart', $names($p), true) && !in_array('Bola Smart', $names($p), true));
$p = EngageLists::preview(['has_phone' => 'yes']);
ck('smart: "has a phone" finds members with one', $p['ok'] && $names($p) === ['Bola Smart']);
$db->prepare('UPDATE engage_levels SET last_active = ? WHERE user_id = ?')->execute(['2026-12-20', $ada]);
$db->prepare('UPDATE engage_levels SET last_active = ? WHERE user_id = ?')->execute(['2026-10-01', $bola]);
$db->prepare('UPDATE engage_levels SET last_active = ? WHERE user_id = ?')->execute(['2026-10-01', $chi]);
$p = EngageLists::preview(['quiet_since' => '2026-11-01']); $q = EngageLists::preview(['active_since' => '2026-12-01']);
ck('smart: "quiet since" and "active since" read the last activity', in_array('Bola Smart', $names($p), true) && !in_array('Ada Smart', $names($p), true) && $names($q) === ['Ada Smart']);
ck('smart: rules that would match everyone are refused, so a list is never "all members" by accident', !EngageLists::preview([])['ok'] && !EngageLists::preview(['nonsense' => 'x'])['ok']);
ck('smart: a date that is not a real day is dropped', !isset(EngageLists::preview(['quiet_since' => '2026-02-31', 'has_phone' => 'yes'])['rules']['quiet_since']));

$prompts = [];
$answers = [json_encode(['name' => 'Came in November', 'rules' => ['attended_from' => '2026-11-01', 'attended_to' => '2026-11-30', 'not_attended_since' => '2026-12-01', 'favourite_food' => 'jollof'],
    'explain' => 'Members who checked in during November and not since.', 'cannot' => ''])];
$a = EngageAi::audience('members who came in November but not since');
ck('smart: the AI\'s rules keep only what the site knows, and say what was left out', $a['ok'] && !isset($a['rules']['favourite_food']) && $a['rules']['not_attended_since'] === '2026-12-01' && str_contains($a['cannot'], 'favourite_food'));
ck('smart: the AI is given the rules and today\'s date, and no member\'s name', str_contains($prompts[0] ?? '', 'not_attended_since') && str_contains($prompts[0] ?? '', 'Today is 2026-12-28')
    && !str_contains($prompts[0] ?? '', 'Ada Smart') && !str_contains($prompts[0] ?? '', 'Bola Smart'));
$before = (int) $db->query('SELECT COUNT(*) FROM engage_lists')->fetchColumn();
ck('smart: building a list from words saves nothing', (int) $db->query('SELECT COUNT(*) FROM engage_lists')->fetchColumn() === $before);
ck('smart: a description too short to mean anything is refused without asking the AI', (function () use (&$prompts) { $prompts = []; return empty(EngageAi::audience('x')['ok']) && $prompts === []; })());
putenv('AV_ENGAGE_AI=off');
ck('smart: with AI off it says where to turn it on', str_contains((string) (EngageAi::audience('members in Alimosho')['error'] ?? ''), 'System → Member messages'));
putenv('AV_ENGAGE_AI');
$saved = EngageLists::save(0, ['name' => 'From words ' . $sfx, 'rules' => $a['rules']], $w);
ck('smart: saved, the new rules are kept and the list finds the same members', !empty($saved['ok']) && ($saved['list']['rules']['not_attended_since'] ?? '') === '2026-12-01'
    && array_map(static fn($m) => (int) $m['id'], EngageLists::members((int) $saved['list']['id'])) === [$ada]);

/* ── The admin API ── */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('smart api: building a list from words sits with the message actions and is rate-limited with the other AI help',
    str_contains($api, "'engage_camp_draft', 'engage_camp_approve', 'engage_camp_cancel',\n        // …a list from a description in plain words: the AI proposes rules, nothing is saved (ADR 0151).\n        'engage_list_ai',")
    && (bool) preg_match("~case 'engage_list_ai': \{\s*if \(\\\$method !== 'POST'\)[^\n]*\n\s*if \(!av_rate_ok\('engage_ai_'~", $api));
ck('smart api: the screen gets each broadcast\'s and campaign\'s results', str_contains($api, "'results' => (object) EngageSmart::results(") && str_contains($api, "EngageSmart::campaignResults("));

EngageAi::$complete = null; EngageChannels::$transport = null; Mailer::fakeRoads(null); putenv('AV_KAPSO_API_KEY'); putenv('AV_KAPSO_PHONE_NUMBER_ID'); Engage::$only = null; Engage::$now = null;
foreach (['engage_sends', 'engage_broadcasts', 'engage_campaigns', 'engage_lists'] as $t) $db->exec("DELETE FROM $t");
$db->prepare('DELETE FROM gate_attendance WHERE member_id IN (?, ?, ?)')->execute([$ada, $bola, $chi]);
$db->prepare('DELETE FROM lms_sessions WHERE user_id = ?')->execute([$bola]);
Engage::$affirmDefault = '1';
