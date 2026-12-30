<?php
/**
 * tests/engagelevels.test.php — member messages, part two:
 *   · levels come from engagement with messages AND activity; quiet members still get messages;
 *   · lists choose who a broadcast goes to, and can be edited;
 *   · a broadcast needs a second person, goes at member time, outside quiet hours, once;
 *   · every copy is the member's own (their facts, not only their name);
 *   · SMS/WhatsApp keep to every provider limit, pause on 429, retry what can be retried;
 *   · tracked links record a click and cannot be turned into an open redirect;
 *   · the AI is off by default, and its output is checked before anyone sees it;
 *   · seasons and moving holidays are found; nothing in the library is religious.
 * Run via tests/run.php (provides ck()). No network: transports are replaced.
 */
declare(strict_types=1);
Engage::$affirmDefault = '0';   /* these checks count sends as they did before the affirmation was on by default (ADR 0156) */

$sfx = bin2hex(random_bytes(3));
$db = Database::pdo();
Engage::ensure(); EngageLevels::ensure(); EngageLists::ensure(); EngageBroadcasts::ensure();
foreach (['engage_sends', 'engage_signals', 'engage_levels', 'engage_broadcasts', 'engage_lists'] as $t) $db->exec("DELETE FROM $t");
Database::metaSet('engage_onboarding_from', '2099-01-01'); Database::metaSet('engage_pause_sms', ''); Database::metaSet('engage_pause_whatsapp', '');
Database::metaSet('engage_levels_day', '');
foreach (['AV_TERMII_API_KEY', 'AV_TERMII_SENDER_ID', 'AV_AT_USERNAME', 'AV_AT_API_KEY', 'AV_SMS_PROVIDER', 'AV_KAPSO_API_KEY', 'AV_KAPSO_PHONE_NUMBER_ID',
          'AV_ENGAGE_WA_DAILY', 'AV_ENGAGE_WA_RPM', 'AV_ENGAGE_SMS_RPM', 'AV_ENGAGE_QUIET', 'AV_ENGAGE_AI', 'AV_ENGAGE_DELIVERY'] as $k) putenv($k);
$at = static function (string $utc): void { Engage::$now = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->getTimestamp(); };
$at('2026-12-15 10:00:00');   // Tuesday, 11:00 Lagos

$mk = static function (string $name, string $centre, string $joined, string $phone = '') use ($db, $sfx): int {
    $db->prepare("INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, 'x', 'member', 'active')")->execute([$name, strtolower(strtok($name, ' ')) . '.' . $sfx . '@av.test']);
    $id = (int) $db->lastInsertId();
    MemberRoster::ensure();
    $db->prepare('INSERT INTO member_profiles (user_id, phone, joined_on, centre) VALUES (?, ?, ?, ?)')->execute([$id, $phone, $joined, $centre]);
    Prefs::set($id, 'tz', 'Africa/Lagos');
    return $id;
};
$ada = $mk('Ada Okafor', 'Alimosho', '2026-06-15', '0803 111 2222');     // six months a member
$bola = $mk('Bola Ade', 'Ikeja', '2026-01-10', '0803 333 4444');
$chi = $mk('Chi Eze', 'Alimosho', '2025-02-01');
$new = $mk('Nkem New', 'Ikeja', '2026-12-10');
Engage::$only = [$ada, $bola, $chi, $new];
putenv('AV_AT_USERNAME=av'); putenv('AV_AT_API_KEY=ak');   // SMS can be chosen only when it can be sent
Engage::savePrefs($ada, ['channels' => ['email', 'sms']]); Engage::savePrefs($bola, ['channels' => ['sms']]);
putenv('AV_AT_USERNAME'); putenv('AV_AT_API_KEY');

/* ── Levels: from what members do ───────────────────────────────────── */
ck('lvl: a click is a signal, once a day per message', EngageLevels::record($ada, 'click', 'bcast:1') && !EngageLevels::record($ada, 'click', 'bcast:1'));
ck('lvl: an open is not a signal (Apple Mail opens everything)', !EngageLevels::record($ada, 'open', 'x'));
for ($i = 0; $i < 12; $i++) $db->prepare('INSERT INTO engage_signals (user_id, kind, ref, day, at) VALUES (?,?,?,?,?)')->execute([$ada, 'declare', 'affirm:' . $i, '2026-12-' . sprintf('%02d', 1 + $i), '2026-12-' . sprintf('%02d', 1 + $i) . ' 07:00:00']);
$db->prepare('INSERT INTO engage_signals (user_id, kind, ref, day, at) VALUES (?,?,?,?,?)')->execute([$bola, 'click', 'old', '2026-09-20', '2026-09-20 08:00:00']);
EngageLevels::recompute(Engage::members());
ck('lvl: a member who acts on most messages is a champion', EngageLevels::levelOf($ada) === 'champion');
ck('lvl: …and her best hour is learned from when she acts', EngageLevels::get($ada)['best_hour'] === 7);
ck('lvl: someone quiet for ~3 months is at risk or quieter', in_array(EngageLevels::levelOf($bola), ['at_risk', 'dormant'], true));
ck('lvl: someone who joined days ago is new', EngageLevels::levelOf($new) === 'new');
ck('lvl: a long-silent member is resting, not removed', in_array(EngageLevels::levelOf($chi), ['dormant', 'sunset'], true));
foreach (EngageLevels::LEVELS as $l) {
    $p = EngageLevels::policy($l);
    ck("lvl: $l members still get the affirmation and the digest", $p['affirm'] !== '' && $p['digest'] !== '' && $p['paid'] >= 1);
}
ck('lvl: the label for resting members is kind', EngageLevels::LABELS['sunset'] === 'Resting');

/* ── Cadence ─────────────────────────────────────────────────────────── */
$mon = new DateTimeImmutable('2026-12-14 08:00', new DateTimeZone('Africa/Lagos'));
$tue = $mon->modify('+1 day'); $wed = $mon->modify('+2 days');
ck('lvl: thrice a week is Monday, Wednesday, Friday', Engage::cadenceDay('thrice', $mon) && !Engage::cadenceDay('thrice', $tue) && Engage::cadenceDay('thrice', $wed));
ck('lvl: monthly is the first Monday', !Engage::cadenceDay('monthly', $mon) && Engage::cadenceDay('monthly', new DateTimeImmutable('2027-01-04')));

/* ── Lists ───────────────────────────────────────────────────────────── */
$l = EngageLists::save(0, ['name' => 'Alimosho members', 'rules' => ['centres' => ['Alimosho']]], 'ed.' . $sfx . '@av.test');
ck('lvl: a list is saved from rules', $l['ok']);
$lid = (int) $l['list']['id'];
$ids = array_map(static fn($m) => (int) $m['id'], EngageLists::members($lid));
sort($ids);
ck('lvl: the list holds the members those rules pick', $ids === [$ada, $chi]);
EngageLists::save($lid, ['name' => 'Alimosho members', 'rules' => ['centres' => ['Alimosho']], 'exclude_ids' => [$chi], 'include_ids' => [$bola]], 'ed.' . $sfx . '@av.test');
$ids = array_map(static fn($m) => (int) $m['id'], EngageLists::members($lid)); sort($ids);
ck('lvl: a list can be updated: add someone, leave someone out', $ids === [$ada, $bola]);
ck('lvl: "All members" always exists', EngageLists::get(0) !== null);

/* ── Personal: their own copy ────────────────────────────────────────── */
$ctx = EngagePersonal::context($ada);
ck('lvl: the context knows first name, centre and months', $ctx['first'] === 'Ada' && $ctx['centre'] === 'Alimosho' && $ctx['months'] === 6);
ck('lvl: tokens are filled from the member', EngagePersonal::render('{first}, {centre} is proud of you.', $ctx) === 'Ada, Alimosho is proud of you.');
ck('lvl: a token they have no value for is dropped cleanly', !str_contains(EngagePersonal::render('Thank you {first} for {project}.', $ctx), '{'));
ck('lvl: the personal line is about her (six-month milestone or her centre)', str_contains(EngagePersonal::line($ctx, 'broadcast'), '6 months') || str_contains(EngagePersonal::line($ctx, 'broadcast'), 'Alimosho'));
ck('lvl: two members get different lines', EngagePersonal::line($ctx, 'broadcast') !== EngagePersonal::line(EngagePersonal::context($bola), 'broadcast'));

/* ── Broadcasts: two people, member time, once ───────────────────────── */
$w = 'writer.' . $sfx . '@av.test'; $ap = 'approver.' . $sfx . '@av.test';
ck('lvl: an unknown placeholder is refused', !EngageBroadcasts::save(0, ['title' => 'Hi', 'body' => 'Hello {nickname}, the summit is coming.', 'list_id' => $lid, 'send_on' => '2026-12-16'], $w)['ok']);
$b = EngageBroadcasts::save(0, ['title' => 'Summit seats, {first}', 'body' => "{first}, seats for the Youth Summit open on Friday.\n\nBring a friend from {centre}.", 'list_id' => $lid,
    'channels' => ['email', 'sms'], 'send_on' => '2026-12-16', 'send_at' => '09:00', 'url' => '/summit/'], $w);
ck('lvl: a broadcast is saved as a draft', $b['ok'] && $b['broadcast']['status'] === 'draft' && in_array('portal', $b['broadcast']['channels'], true));
$bid = (int) $b['broadcast']['id'];
ck('lvl: the writer cannot approve it', !EngageBroadcasts::approve($bid, strtoupper($w))['ok']);
ck('lvl: a second person can', EngageBroadcasts::approve($bid, $ap)['ok']);

$calls = [];
EngageChannels::$transport = static function (string $m, string $url, array $h, string $body) use (&$calls): array {
    $calls[] = ['url' => $url, 'body' => $body];
    return ['status' => 201, 'body' => '{"SMSMessageData":{"Recipients":[{"statusCode":101,"messageId":"A1","status":"Success"}]}}', 'error' => ''];
};
putenv('AV_AT_USERNAME=av'); putenv('AV_AT_API_KEY=ak');
$at('2026-12-16 07:30:00');   // 08:30 Lagos: before its 09:00
$t = Engage::cronTick();
ck('lvl: nothing goes before its time', $t['broadcast'] === 0);
$at('2026-12-16 08:05:00');   // 09:05 Lagos
$t = Engage::cronTick();
$portal = $db->query("SELECT COUNT(*) FROM engage_sends WHERE kind = 'bcast' AND ref = '$bid' AND channel = 'portal'")->fetchColumn();
ck('lvl: at 09:00 member time it reaches the list (portal for both)', (int) $portal === 2);
ck('lvl: …and not people off the list', (int) $db->query("SELECT COUNT(*) FROM engage_sends WHERE kind = 'bcast' AND user_id IN ($chi, $new)")->fetchColumn() === 0);
$smsTo = array_map(static function ($c) { parse_str($c['body'], $f); return $f; }, array_values(array_filter($calls, static fn($c) => str_contains($c['url'], 'messaging'))));
ck('lvl: SMS went to both phones', count($smsTo) === 2);
$adaSms = array_values(array_filter($smsTo, static fn($f) => ($f['to'] ?? '') === '+2348031112222'))[0]['message'] ?? '';
ck('lvl: Ada’s copy is hers: her name and her centre', str_contains($adaSms, 'Ada,') && str_contains($adaSms, 'Alimosho'));
$n = count($calls);
Engage::cronTick();
ck('lvl: a second tick sends nothing again', count($calls) === $n);
ck('lvl: progress is counted on the broadcast', EngageBroadcasts::get($bid)['sent_count'] >= 4 && EngageBroadcasts::get($bid)['status'] === 'sending');

/* ── Quiet hours ─────────────────────────────────────────────────────── */
$b2 = EngageBroadcasts::save(0, ['title' => 'Late note', 'body' => 'A note set for late at night, which must wait.', 'list_id' => $lid, 'send_on' => '2026-12-16', 'send_at' => '21:30'], $w)['broadcast'];
EngageBroadcasts::approve((int) $b2['id'], $ap);
$at('2026-12-16 20:40:00');   // 21:40 Lagos
Engage::cronTick();
ck('lvl: a broadcast due in quiet hours waits', (int) $db->query("SELECT COUNT(*) FROM engage_sends WHERE kind = 'bcast' AND ref = '" . $b2['id'] . "'")->fetchColumn() === 0);
$at('2026-12-17 06:10:00');   // 07:10 Lagos
Engage::cronTick();
ck('lvl: …and goes in the morning', (int) $db->query("SELECT COUNT(*) FROM engage_sends WHERE kind = 'bcast' AND ref = '" . $b2['id'] . "' AND channel = 'portal'")->fetchColumn() === 2);

/* ── Limits ──────────────────────────────────────────────────────────── */
$lagosAt = static fn(string $hm) => new DateTimeImmutable('2026-12-17 ' . $hm, new DateTimeZone('Africa/Lagos'));
$at('2026-12-17 09:00:00');
ck('lvl: quiet hours span midnight (21–07)', EngageGuard::inQuiet($lagosAt('23:30')) && EngageGuard::inQuiet($lagosAt('06:59')) && !EngageGuard::inQuiet($lagosAt('07:00')));
putenv('AV_ENGAGE_QUIET=22-06');
ck('lvl: quiet hours are configurable', !EngageGuard::inQuiet($lagosAt('21:30')) && EngageGuard::inQuiet($lagosAt('22:10')));
putenv('AV_ENGAGE_QUIET');
$db->exec("DELETE FROM engage_sends");
$ins = $db->prepare("INSERT INTO engage_sends (kind, ref, user_id, channel, ok, code, sent_at) VALUES (?,?,?,?,?,?,?)");
$ins->execute(['t', '1', $bola, 'sms', 1, '', gmdate('Y-m-d H:i:s', Engage::nowTs() - 3600)]);
$ins->execute(['t', '2', $bola, 'sms', 1, '', gmdate('Y-m-d H:i:s', Engage::nowTs() - 7200)]);
$g = EngageGuard::check('sms', $bola, 'active', $lagosAt('10:00'), true);
ck('lvl: an active member’s weekly SMS/WhatsApp cap (2) holds', !$g['ok'] && $g['wait'] === 'skip');
ck('lvl: a champion may have more', EngageGuard::check('sms', $bola, 'champion', $lagosAt('10:00'), true)['ok']);
putenv('AV_KAPSO_API_KEY=kk'); putenv('AV_KAPSO_PHONE_NUMBER_ID=123'); putenv('AV_ENGAGE_WA_DAILY=2');
$ins->execute(['t', '3', $chi, 'whatsapp', 1, '', gmdate('Y-m-d H:i:s', Engage::nowTs() - 600)]);
$ins->execute(['t', '4', $new, 'whatsapp', 1, '', gmdate('Y-m-d H:i:s', Engage::nowTs() - 600)]);
$g = EngageGuard::check('whatsapp', $ada, 'champion', $lagosAt('10:00'), true);
ck('lvl: WhatsApp stops at the daily tier for new people…', !$g['ok'] && $g['wait'] === 'later' && str_contains($g['why'], 'tier'));
$ins->execute(['t', '5', $chi, 'whatsapp', 1, '', gmdate('Y-m-d H:i:s', Engage::nowTs() - 3)]);
ck('lvl: …and keeps 6 seconds between two messages to one person', str_contains(EngageGuard::check('whatsapp', $chi, 'champion', $lagosAt('10:00'), true)['why'], '6 seconds'));
putenv('AV_ENGAGE_WA_DAILY');
$retry = EngageGuard::after('whatsapp', ['ok' => false, 'error' => 'HTTP 429', 'code' => '429'], 1);
ck('lvl: a 429 pauses WhatsApp for a minute and schedules a retry', EngageGuard::pausedUntil('whatsapp') > Engage::nowTs() && $retry !== '');
ck('lvl: while paused nothing is sent on it', EngageGuard::check('whatsapp', $ada, 'champion', $lagosAt('10:00'), true)['wait'] === 'later');
ck('lvl: Meta’s per-person marketing cap (131049) waits a day', EngageGuard::after('whatsapp', ['ok' => false, 'error' => 'x', 'code' => '131049'], 1) === gmdate('Y-m-d H:i:s', Engage::nowTs() + 86400));
ck('lvl: a refusal that will not change is not retried', EngageGuard::after('sms', ['ok' => false, 'error' => 'HTTP 400 Invalid number', 'code' => ''], 1) === '');
ck('lvl: retries stop after three attempts', EngageGuard::after('sms', ['ok' => false, 'error' => 'HTTP 503', 'code' => ''], 3) === '');
Database::metaSet('engage_pause_whatsapp', '');
$at('2026-12-17 21:30:00');   // 22:30 Lagos
ck('lvl: SMS waits outside 08:00–20:00 Lagos', EngageGuard::check('sms', $ada, 'champion', new DateTimeImmutable('2026-12-17 14:00', new DateTimeZone('America/New_York')), false)['wait'] === 'later');
putenv('AV_KAPSO_API_KEY'); putenv('AV_KAPSO_PHONE_NUMBER_ID');

/* ── Tracked links ───────────────────────────────────────────────────── */
$u = Engage::trackUrl($ada, 'bcast', '9', 'https://afrovanguard.org.ng/summit/');
parse_str((string) parse_url($u, PHP_URL_QUERY), $q);
ck('lvl: a tracked link goes where it said', Engage::followTrack($q) === 'https://afrovanguard.org.ng/summit/');
ck('lvl: …and records the click', EngageLevels::has($ada, 'click', 'bcast:9'));
ck('lvl: an altered destination is refused (no open redirect)', Engage::followTrack(['to' => 'https://evil.example/'] + $q) === null);
ck('lvl: an altered member is refused', Engage::followTrack(['u' => $bola] + $q) === null);

/* ── AI: off by default; checked when on ─────────────────────────────── */
ck('lvl: tailoring is the default (ADR 0109), but nothing runs with no AI provider', EngageAi::mode() === 'personalise' && (AvRouter::available(AvRouter::JOB_BULK) || !EngageAi::available()));
putenv('AV_ENGAGE_AI=off');
ck('lvl: an explicit "off" turns it off', EngageAi::mode() === 'off' && !EngageAi::available());
putenv('AV_ENGAGE_AI=assist');
ck('lvl: "assist" stays assist', EngageAi::mode() === 'assist');
putenv('AV_ENGAGE_AI=off');
ck('lvl: …so drafting says so', !EngageAi::draftAffirmations(3, 'new_year', $w)['ok']);
putenv('AV_ENGAGE_AI=personalise');
EngageAi::$complete = static fn(string $job, string $prompt, array $o): array => ['ok' => true, 'error' => null, 'text' => str_contains($prompt, 'daily affirmations')
    ? '["I carry my centre with me into every room I enter today.", "Amen, I am blessed and highly favoured.", "' . str_repeat('x', 400) . '"]'
    : (str_contains($prompt, 'ONE member') ? 'Ada, after 6 months in Alimosho, your seat at the Youth Summit is waiting from Friday.' : '["Shorter: summit seats open Friday."]')];
$d = EngageAi::draftAffirmations(3, 'new_year', $w);
ck('lvl: AI drafts are saved as drafts for a person to approve', $d['ok'] && count($d['made']) === 1 && $d['made'][0]['status'] === 'draft');
ck('lvl: …and a religious or overlong line is refused by the checks', $d['refused'] === 2);
ck('lvl: rework gives options, saves nothing', EngageAi::rework('Seats for the Youth Summit open on Friday for every member.', 'sms', 'shorter')['options'] === ['Shorter: summit seats open Friday.']);
ck('lvl: personalising uses only facts it was given', EngageAi::personalise('Seats for the Youth Summit open on Friday.', $ctx, 'email') !== '');
EngageAi::$complete = static fn(string $j, string $p, array $o): array => ['ok' => true, 'error' => null, 'text' => 'Ada, your 14 years of service and 9 awards make you ready.'];
ck('lvl: a rewrite with a number it was not given is dropped', EngageAi::personalise('Seats for the Youth Summit open on Friday.', $ctx, 'email') === '');
$s = EngageAi::schedule($lid, '2026-12-17');
ck('lvl: a schedule suggestion is always usable, never in quiet hours', $s['ok'] && $s['local_time'] >= '08:00' && $s['local_time'] <= '19:00');
EngageAi::$complete = null; putenv('AV_ENGAGE_AI');

/* ── Seasons, and the ethos ─────────────────────────────────────────── */
ck('lvl: Christmas week is the Christmas season', (EngageLibrary::season('2026-12-24')['key'] ?? '') === 'christmas');
ck('lvl: an ordinary day has no season, so the ethos rotation speaks', EngageLibrary::season('2026-12-11') === null && EngageLibrary::season('2027-07-15') === null && EngageLibrary::season('2027-05-10') === null);
ck('lvl: …and its declaration is an ethos line, not the weather', !str_starts_with(EngageLibrary::suggest('2026-12-11')['tag'], 'season:') && !preg_match('/harmattan|dusty|rain/i', EngageLibrary::suggest('2026-12-11')['body']));
$longest = 0;
foreach (EngageLibrary::lib()['seasons'] as $sk => $sv) if (isset($sv['md'])) {
    [$f, $t] = $sv['md']; $a = new DateTimeImmutable("2027-$f"); $b = new DateTimeImmutable(($t < $f ? '2028-' : '2027-') . $t);
    $longest = max($longest, $a->diff($b)->days + 1);
}
ck('lvl: no fixed season runs longer than a month, so none crowds out the ethos', $longest <= 31);
$off = [];
foreach (EngageLibrary::lib()['seasons'] as $sk => $sv) foreach ($sv['lines'] as $l) if (!preg_match('/Vanguard|Afrovanguard|African Model|Africa arise|our values|my centre|my circle|our movement|ethos/u', $l)) $off[] = $sk;
ck('lvl: every seasonal line ties back to Afrovanguard', $off === [] || print_r($off, true) === '');
ck('lvl: Easter 2027 is found (28 March)', EngageLibrary::movingWindow('easter', 2027)[0] <= '2027-03-28' && EngageLibrary::movingWindow('easter', 2027)[1] >= '2027-03-28');
$mList = EngageLibrary::lib()['mottos'];
$mSeen = [];
for ($i = 0; $i < count($mList); $i++) $mSeen[] = EngageLibrary::motto((new DateTimeImmutable('2026-12-11'))->modify("+$i day")->format('Y-m-d'));
ck('lvl: the Today motto changes from one day to the next', EngageLibrary::motto('2026-12-11') !== EngageLibrary::motto('2026-12-12'));
ck('lvl: …and none repeats until every motto has had its day', count(array_unique($mSeen)) === count($mList) && count($mList) >= 28);
$words = json_encode(EngageLibrary::lib(), JSON_UNESCAPED_UNICODE);
ck('lvl: the library has no religious wording (Afrovanguard is not religious)', !preg_match('/\b(amen|pray|prayer|blessed|God|divine|holy|worship)\b/i', $words));

/* ── NGV: the escalation mailboxes ──────────────────────────────────── */
putenv('AV_NGV_ESCALATION_EMAILS');
ck('lvl: NGV escalations go to academy@ and cacentre@ by default', StaffContacts::ngvEmails() === ['academy@afrovanguard.org.ng', 'cacentre@afrovanguard.org.ng']);
putenv('AV_NGV_ESCALATION_EMAILS=desk@afrovanguard.org.ng; not-an-email');
ck('lvl: …and can be changed (bad addresses dropped)', StaffContacts::ngvEmails() === ['desk@afrovanguard.org.ng']);
putenv('AV_NGV_ESCALATION_EMAILS');

EngageChannels::$transport = null; Engage::$only = null; Engage::$now = null;
putenv('AV_AT_USERNAME'); putenv('AV_AT_API_KEY');
foreach (['engage_sends', 'engage_signals', 'engage_levels', 'engage_broadcasts', 'engage_lists'] as $t) $db->exec("DELETE FROM $t");

/* ── The Cloudflare Worker: queue, lease, report, signatures ────────── */
$db->exec('DELETE FROM engage_sends');
Engage::$only = [$ada]; Engage::$now = (new DateTimeImmutable('2026-12-18 09:00:00', new DateTimeZone('UTC')))->getTimestamp();
putenv('AV_ENGAGE_DELIVERY=worker'); putenv('AV_AT_USERNAME=av'); putenv('AV_AT_API_KEY=ak');
$lid = (int) EngageLists::save(0, ['name' => 'Worker list', 'include' => [$ada]], $w)['list']['id'];
$wb = EngageBroadcasts::save(0, ['title' => 'Worker test', 'body' => 'A message the Worker carries to the phone.', 'list_id' => $lid, 'channels' => ['sms'], 'send_on' => '2026-12-18', 'send_at' => '09:00', 'zone' => 'lagos'], $w)['broadcast'];
EngageBroadcasts::approve((int) $wb['id'], $ap);
$sent = 0; EngageChannels::$transport = static function () use (&$sent) { $sent++; return ['status' => 500, 'body' => '', 'error' => 'must not be called']; };
/* Ada is active, so no win-back SMS takes her week's SMS before the broadcast (queued sends count toward the cap). */
EngageLevels::record($ada, 'declare', 'test');
Engage::cronTick();
$q = $db->query("SELECT * FROM engage_sends WHERE kind = 'bcast' AND ref = '" . $wb['id'] . "' AND channel = 'sms'")->fetch(PDO::FETCH_ASSOC);
ck('wrk: in worker mode the site queues SMS instead of sending', $q && $q['code'] === 'queued' && $sent === 0 && str_contains((string) $q['payload'], '+2348031112222'));
putenv('AV_WORKER_SECRET=' . str_repeat('k', 40));
$ts = (string) Engage::nowTs(); $bodyJ = '{"action":"pull"}';
ck('wrk: a correct signature is accepted', EngageWorker::refuse($ts, EngageWorker::sign(str_repeat('k', 40), $ts, $bodyJ), $bodyJ) === null);
ck('wrk: a wrong one is refused', EngageWorker::refuse($ts, EngageWorker::sign('x' . str_repeat('k', 39), $ts, $bodyJ), $bodyJ) !== null);
ck('wrk: an old one is refused', EngageWorker::refuse((string) (Engage::nowTs() - 400), EngageWorker::sign(str_repeat('k', 40), (string) (Engage::nowTs() - 400), $bodyJ), $bodyJ) !== null);
$node = trim((string) shell_exec('node -e ' . escapeshellarg('const c=require("crypto");process.stdout.write(c.createHmac("sha256","' . str_repeat('k', 40) . '").update("' . $ts . '.' . $bodyJ . '").digest("hex"))') . ' 2>/dev/null'));
ck('wrk: the Worker’s signature (Web Crypto HMAC-SHA256) matches the site’s', $node === '' || $node === EngageWorker::sign(str_repeat('k', 40), $ts, $bodyJ));
$jobs = array_values(array_filter(EngageWorker::pull(), static fn($j) => $j['title'] === 'Worker test'));
ck('wrk: pull hands out the queued send', count($jobs) === 1 && $jobs[0]['to'] === '+2348031112222' && $jobs[0]['channel'] === 'sms');
ck('wrk: …once: a second pull gets nothing while it is leased', EngageWorker::pull() === []);
EngageWorker::report([['id' => $jobs[0]['id'], 'ok' => false, 'provider' => 'termii', 'error' => 'HTTP 429', 'code' => '429']]);
$q = $db->query('SELECT * FROM engage_sends WHERE id = ' . (int) $jobs[0]['id'])->fetch(PDO::FETCH_ASSOC);
ck('wrk: a 429 from the Worker pauses SMS and schedules a retry', (int) $q['ok'] === 0 && $q['retry_at'] !== '' && EngageGuard::pausedUntil('sms') > Engage::nowTs());
Database::metaSet('engage_pause_sms', '');
$db->exec("UPDATE engage_sends SET code = 'leased', retry_at = '2099-01-01 00:00:00' WHERE id = " . (int) $jobs[0]['id']);
EngageWorker::report([['id' => $jobs[0]['id'], 'ok' => true, 'provider' => 'termii', 'error' => '', 'code' => '']]);
ck('wrk: a success is written as delivered', (int) $db->query('SELECT ok FROM engage_sends WHERE id = ' . (int) $jobs[0]['id'])->fetchColumn() === 1);
ck('wrk: a report for a row the Worker does not hold changes nothing', EngageWorker::report([['id' => 999999, 'ok' => true]])['written'] === 0);
putenv('AV_ENGAGE_DELIVERY'); putenv('AV_WORKER_SECRET'); putenv('AV_AT_USERNAME'); putenv('AV_AT_API_KEY');
EngageChannels::$transport = null; Engage::$only = null; Engage::$now = null;
$db->exec('DELETE FROM engage_sends'); $db->exec('DELETE FROM engage_broadcasts'); $db->exec('DELETE FROM engage_lists');

/* ── Seasonal email ──────────────────────────────────────────────────── */
$html = Mailer::shell('Hi', ['x'], null, '', ['accent' => EngageLibrary::theme('christmas')['accent'], 'eyebrow' => 'Christmas', 'banner' => 'https://afrovanguard.org.ng/assets/engage/seasons/christmas.jpg', 'banner_alt' => 'Christmas']);
ck('lvl: a season colours the email band and shows its banner', str_contains($html, '#B3261E') && str_contains($html, 'seasons/christmas.jpg') && str_contains($html, '>Christmas<'));
ck('lvl: an http (not https) banner is not shown', !str_contains(Mailer::shell('Hi', ['x'], null, '', ['banner' => 'http://x.test/a.jpg']), 'x.test'));
ck('lvl: every library season has an email theme', array_diff(array_keys(EngageLibrary::lib()['seasons']), array_keys(EngageLibrary::THEMES)) === []);
ck('lvl: two lists cannot share a name', EngageLists::save(0, ['name' => 'Twin'], 'x')['ok'] && !EngageLists::save(0, ['name' => 'twin'], 'x')['ok']);
$db->exec('DELETE FROM engage_lists');
Engage::$affirmDefault = '1';
