<?php
/**
 * tests/engageaudit.test.php — fixes from the member-messages audit (ADR 0152):
 *   · a member's AI copy of a broadcast is written once, never again on every cron run while their email waits;
 *   · a long WhatsApp keeps its link and stop link and stays inside Meta's 1,024 characters;
 *   · whoever last changed a broadcast cannot approve it;
 *   · a changed list sends approved messages back for approval, and cannot change while one is going out;
 *   · "signed in" counts portal visits and sign-ins whose session has since ended;
 *   · sends queued for the Worker count toward the caps; a broadcast's capped copy waits rather than being lost;
 *   · results say how many were reached outside the portal and count each member once across a campaign;
 *   · a night owl's best time is 19:00, not 08:00; links like //host are refused; "has a phone" means a usable one.
 * Run via tests/run.php (provides ck()). No network.
 */
declare(strict_types=1);
Engage::$affirmDefault = '0';   /* these checks count sends as they did before the affirmation was on by default (ADR 0156) */

$sfx = bin2hex(random_bytes(3));
$db = Database::pdo();
Engage::ensure(); EngageLevels::ensure(); EngageLists::ensure(); EngageBroadcasts::ensure(); EngageCampaigns::ensure(); GateAttendance::ensure();
foreach (['engage_sends', 'engage_broadcasts', 'engage_campaigns', 'engage_lists'] as $t) $db->exec("DELETE FROM $t");
Database::metaSet('engage_onboarding_from', '2099-01-01');
foreach (['AV_ENGAGE_AI', 'AV_ENGAGE_QUIET', 'AV_ENGAGE_DELIVERY', 'AV_ENGAGE_EMAIL_PER_TICK'] as $k) putenv($k);
$at = static function (string $utc): void { Engage::$now = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->getTimestamp(); };
$at('2026-12-15 10:00:00');
$mk = static function (string $name, string $phone = '') use ($db, $sfx): int {
    $db->prepare("INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, 'x', 'member', 'active')")->execute([$name, strtolower(str_replace(' ', '.', $name)) . '.au' . $sfx . '@av.test']);
    $id = (int) $db->lastInsertId();
    MemberRoster::ensure();
    $db->prepare('INSERT INTO member_profiles (user_id, joined_on, centre, phone) VALUES (?, ?, ?, ?)')->execute([$id, '2026-03-01', 'Alimosho', $phone]);
    Prefs::set($id, 'tz', 'Africa/Lagos');
    Prefs::set($id, Engage::PREF_CHANNELS, 'email');
    EngageLevels::record($id, 'declare', 'test');   // active, so no win-back competes
    return $id;
};
$ids = [$mk('Ada Audit'), $mk('Bola Audit'), $mk('Chi Audit'), $mk('Dayo Audit'), $mk('Efe Audit')];
Engage::$only = $ids;
$w = 'writer.' . $sfx . '@av.test'; $ap = 'approver.' . $sfx . '@av.test'; $ed = 'editor.' . $sfx . '@av.test';
$lid = (int) EngageLists::save(0, ['name' => 'Audit ' . $sfx, 'include' => $ids], $w)['list']['id'];
$body = static fn(string $t): array => ['title' => $t . ' ' . $sfx, 'body' => 'The Alimosho centre meets on Saturday morning; come and bring one friend with you.', 'list_id' => $lid, 'channels' => ['email'],
    'send_on' => '2026-12-16', 'send_at' => '09:00', 'zone' => 'lagos', 'personalise' => 1];

/* ── The AI copy is written once per member ── */
$calls = 0;
EngageAi::$complete = static function (string $job, string $prompt, array $o) use (&$calls): array {
    $calls++;
    return ['ok' => true, 'error' => null, 'text' => 'Saturday morning at the Alimosho centre: come, and bring one friend with you.'];
};
putenv('AV_ENGAGE_AI=personalise'); putenv('AV_ENGAGE_EMAIL_PER_TICK=1');
$b = EngageBroadcasts::save(0, $body('Saturday'), $w)['broadcast'];
EngageBroadcasts::approve((int) $b['id'], $ap);
$at('2026-12-16 08:30:00');   // 09:30 Lagos
for ($i = 0; $i < 6; $i++) { EngageGuard::$emailTick = 0; Engage::cronTick(); }
$emails = (int) $db->query("SELECT COUNT(*) FROM engage_sends WHERE kind = 'bcast' AND ref = '" . $b['id'] . "' AND channel = 'email'")->fetchColumn();
ck('audit: one email a run goes, so the five go over five runs', $emails === 5);
ck('audit: …and the AI wrote each member’s copy once, not once a run while they waited', $calls === 5);
$kept = (string) $db->query("SELECT payload FROM engage_sends WHERE kind = 'bcast' AND ref = '" . $b['id'] . "' AND user_id = " . $ids[4] . " AND channel = 'portal'")->fetchColumn();
ck('audit: the AI copy is kept with the member’s portal copy', str_contains($kept, 'Saturday morning at the Alimosho centre'));
putenv('AV_ENGAGE_AI'); putenv('AV_ENGAGE_EMAIL_PER_TICK'); EngageAi::$complete = null;

/* ── A long WhatsApp ── */
$long = ['title' => 'A long heading for a long message, Ada', 'wa' => str_repeat('Every word of this matters to the member reading it. ', 40),
         'url' => 'https://afrovanguard.org.ng/portal/go.php?u=1&k=bcast&r=9%40whatsapp&to=https%3A%2F%2Fafrovanguard.org.ng%2Fportal%2F&s=0123456789abcdef01234567',
         'wa_stop' => 'https://afrovanguard.org.ng/portal/engage-stop.php?t=1.0123456789abcdef0123456789abcdef&what=whatsapp'];
$p2 = EngageChannels::waBody($long);
$filled = str_replace(['{{1}}', '{{2}}'], [EngageChannels::waParam($long['title']), $p2], EngageChannels::WA_BODY);
ck('audit: a long WhatsApp keeps its link and its stop link', str_contains($p2, $long['url']) && str_ends_with($p2, 'To stop WhatsApp messages: ' . $long['wa_stop']));
ck('audit: …and the filled template stays inside 1,024 characters', mb_strlen($filled) <= EngageChannels::WA_MAX);
ck('audit: …with the words cut, marked with an ellipsis', str_contains($p2, '… ' . $long['url']));
$short = EngageChannels::waBody(['title' => 'Hi', 'wa' => 'See you on Saturday.', 'url' => 'https://x.test/a', 'wa_stop' => 'https://x.test/s']);
ck('audit: a short WhatsApp is untouched', $short === 'See you on Saturday. https://x.test/a To stop WhatsApp messages: https://x.test/s');

/* ── Whoever last changed it cannot approve it ── */
$d = EngageBroadcasts::save(0, $body('Draft'), $w)['broadcast'];
EngageBroadcasts::save((int) $d['id'], ['title' => 'Draft changed ' . $sfx] + $body('Draft'), $ed);
ck('audit: someone who rewrote another’s draft cannot then approve it alone', str_contains((string) (EngageBroadcasts::approve((int) $d['id'], $ed)['error'] ?? ''), 'wrote or last changed'));
ck('audit: …the writer still cannot', empty(EngageBroadcasts::approve((int) $d['id'], $w)['ok']));
ck('audit: …a third person can', !empty(EngageBroadcasts::approve((int) $d['id'], $ap)['ok']));

/* ── A changed list ── */
$l2 = (int) EngageLists::save(0, ['name' => 'Audit two ' . $sfx, 'include' => [$ids[0]]], $w)['list']['id'];
$a2 = EngageBroadcasts::save(0, ['list_id' => $l2, 'send_on' => '2026-12-30'] + $body('Approved'), $w)['broadcast'];
EngageBroadcasts::approve((int) $a2['id'], $ap);
$r = EngageLists::save($l2, ['name' => 'Audit two ' . $sfx, 'include' => [$ids[0]]], $w);
ck('audit: saving a list unchanged leaves its approved message approved', $r['unapproved'] === 0 && EngageBroadcasts::get((int) $a2['id'])['status'] === 'approved');
$r = EngageLists::save($l2, ['name' => 'Audit two ' . $sfx, 'include' => $ids], $w);
ck('audit: changing who is on it sends the approved message back for approval', $r['unapproved'] === 1 && EngageBroadcasts::get((int) $a2['id'])['status'] === 'draft');
$db->prepare("UPDATE engage_broadcasts SET status = 'sending' WHERE id = ?")->execute([(int) $a2['id']]);
ck('audit: a list cannot change while a message to it is going out', str_contains((string) (EngageLists::save($l2, ['name' => 'Audit two ' . $sfx, 'include' => [$ids[1]]], $w)['error'] ?? ''), 'going out to this list now'));
ck('audit: …nor be removed', empty(EngageLists::delete($l2, $w)['ok']));
$db->prepare("UPDATE engage_broadcasts SET status = 'cancelled' WHERE id = ?")->execute([(int) $a2['id']]);

/* ── "Signed in" ── */
$cid = 999000 + random_int(1, 900);
ck('audit: a portal visit since the campaign began counts as signed in', (function () use ($db, $ids, $cid) {
    $db->prepare("INSERT INTO engage_signals (user_id, kind, ref, day, at) VALUES (?, 'visit', '', '2026-12-22', '2026-12-22 08:00:00')")->execute([$ids[1]]);
    return EngageSmart::acted($cid, $ids[1], 'login', '2026-12-21') && !EngageSmart::acted($cid, $ids[1], 'login', '2026-12-23');
})());
ck('audit: …and so does a sign-in whose session has since been deleted (signed out)', (function () use ($db, $ids, $cid) {
    $db->prepare('UPDATE lms_users SET last_login = ? WHERE id = ?')->execute(['2026-12-22 09:00:00', $ids[2]]);
    return EngageSmart::acted($cid, $ids[2], 'login', '2026-12-21') && !EngageSmart::acted($cid, $ids[3], 'login', '2026-12-21');
})());

/* ── Caps ── */
$at('2026-12-18 10:00:00');
$local = Engage::at('Africa/Lagos');
/* As many WhatsApps as an active member's week allows, queued for the Worker an hour ago and not yet reported. */
for ($i = 1, $cap = (int) EngageLevels::policy('active')['paid']; $i <= $cap; $i++)
    $db->prepare("INSERT INTO engage_sends (kind, ref, user_id, channel, ok, attempts, code, sent_at) VALUES ('gift', ?, ?, 'whatsapp', 0, 1, 'queued', ?)")->execute(['g' . $i, $ids[3], gmdate('Y-m-d H:i:s', Engage::nowTs() - 3600)]);
$g = EngageGuard::check('whatsapp', $ids[3], 'active', $local, false);
ck('audit: a WhatsApp queued for the Worker counts toward the member’s weekly cap', !$g['ok'] && $g['wait'] === 'skip');
putenv('AV_KAPSO_API_KEY=kk'); putenv('AV_KAPSO_PHONE_NUMBER_ID=123');
$db->prepare("UPDATE member_profiles SET phone = '08031234567' WHERE user_id = ?")->execute([$ids[3]]);
Prefs::set($ids[3], Engage::PREF_CHANNELS, 'whatsapp');
$cb = EngageBroadcasts::save(0, ['list_id' => $lid, 'channels' => ['whatsapp'], 'send_on' => '2026-12-18', 'send_at' => '09:00'] + $body('Capped'), $w)['broadcast'];
EngageBroadcasts::approve((int) $cb['id'], $ap);
EngageChannels::$transport = static fn(): array => ['status' => 200, 'body' => '{"messages":[{"id":"w"}]}', 'error' => ''];
$row = static fn() => $db->query("SELECT code, retry_at FROM engage_sends WHERE kind = 'bcast' AND ref = '" . $cb['id'] . "' AND user_id = " . $ids[3] . " AND channel = 'whatsapp'")->fetch(PDO::FETCH_ASSOC);
Engage::cronTick();
$x = $row();
ck('audit: a broadcast’s WhatsApp past the cap waits half a day instead of being dropped', $x && $x['code'] === 'capped' && $x['retry_at'] === '2026-12-18 22:00:00');
$db->exec("DELETE FROM engage_sends WHERE kind = 'gift'");
$at('2026-12-18 22:05:00');   // 23:05 Lagos: quiet hours, nothing goes
Engage::cronTick();
$at('2026-12-19 08:05:00');   // 09:05 Lagos: the cap has room now
Engage::cronTick();
$ok = (int) $db->query("SELECT ok FROM engage_sends WHERE kind = 'bcast' AND ref = '" . $cb['id'] . "' AND user_id = " . $ids[3] . " AND channel = 'whatsapp'")->fetchColumn();
ck('audit: …and goes once there is room', $ok === 1);
putenv('AV_KAPSO_API_KEY'); putenv('AV_KAPSO_PHONE_NUMBER_ID'); EngageChannels::$transport = null;

/* ── Results ── */
$res = EngageSmart::results([(int) $b['id'], (int) $cb['id']]);
ck('audit: results say how many were reached outside the portal (email is off in tests; Dayo’s WhatsApp went)',
    $res[(int) $b['id']]['reached'] === 5 && $res[(int) $b['id']]['outside'] === 0 && $res[(int) $cb['id']]['outside'] === 1 && $res[(int) $cb['id']]['reached'] === 5);
$camp = EngageSmart::campaignResults(987654321);
ck('audit: a campaign with no messages has zero results', $camp['reached'] === 0 && $camp['signed_in'] === 0);

/* ── Small ones ── */
$db->prepare("INSERT INTO engage_levels (user_id, level, best_hour, updated_at) VALUES (?, 'active', 0, '') ON CONFLICT(user_id) DO UPDATE SET best_hour = 0")->execute([$ids[4]]);
ck('audit: a member most active at 01:00 their time gets best-time messages at 19:00, not 08:00', EngageSmart::sendAt(['zone' => 'best', 'send_at' => '10:00'], $ids[4], new DateTimeZone('Africa/Lagos')) === '19:00');
ck('audit: a link starting // (another site) is refused', str_contains((string) (EngageBroadcasts::save(0, ['url' => '//evil.example/x'] + $body('Link'), $w)['error'] ?? ''), 'The link must be'));
ck('audit: …a site path is still fine', !empty(EngageBroadcasts::save(0, ['url' => '/summit/'] + $body('Link ok'), $w)['ok']));
$db->prepare("UPDATE member_profiles SET phone = '12345' WHERE user_id = ?")->execute([$ids[0]]);
$names = EngageLists::preview(['has_phone' => 'yes'])['sample'] ?? [];
ck('audit: "has a phone" leaves out a number that would not send', !in_array('Ada Audit', $names, true) && in_array('Dayo Audit', $names, true));

Engage::$only = null; Engage::$now = null;
foreach (['engage_sends', 'engage_broadcasts', 'engage_campaigns', 'engage_lists'] as $t) $db->exec("DELETE FROM $t");
$db->prepare('DELETE FROM engage_signals WHERE user_id IN (' . implode(',', $ids) . ')')->execute();
Engage::$affirmDefault = '1';
