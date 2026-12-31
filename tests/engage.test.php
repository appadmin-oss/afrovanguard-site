<?php
/**
 * tests/engage.test.php — member messages (lib/Engage.php, lib/EngageChannels.php).
 *
 * The framework's stress tests, as checks:
 *   · the editor is away: the reserve still gives a fresh declaration each day;
 *   · nobody approves their own declaration;
 *   · a day's edition is fixed once and never changes under a reader;
 *   · each member gets the affirmation at THEIR time, in their own zone, once;
 *   · a pause, or a setting changed just before sending, is respected;
 *   · the stop link works without signing in, and only with the right key;
 *   · SMS falls over from Termii to Africa's Talking; SMS stays inside three segments;
 *   · WhatsApp sends one approved template with two clean parameters;
 *   · onboarding sends one step at a time, in order, once each.
 * Run via tests/run.php (provides ck()). No network: the transport is replaced.
 */
declare(strict_types=1);
Engage::$affirmDefault = '0';   /* these checks count sends as they did before the affirmation was on by default (ADR 0156) */

$sfx = bin2hex(random_bytes(3));
$db = Database::pdo();
Engage::ensure();
foreach (['engage_affirmations', 'engage_editions', 'engage_digests', 'engage_sends'] as $t) $db->exec("DELETE FROM $t");
/* Onboarding is checked on its own below; until then no member counts as new. */
Database::metaSet('engage_warned_on', ''); Database::metaSet('engage_onboarding_from', '2099-01-01');
foreach (['AV_TERMII_API_KEY', 'AV_TERMII_SENDER_ID', 'AV_AT_USERNAME', 'AV_AT_API_KEY', 'AV_SMS_PROVIDER', 'AV_KAPSO_API_KEY', 'AV_KAPSO_PHONE_NUMBER_ID', 'AV_ENGAGE_PUBLISHERS'] as $k) putenv($k);

/* A fixed clock: Monday 14 December 2026, 04:00 UTC = 05:00 in Lagos. */
$at = static function (string $utc): void { Engage::$now = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->getTimestamp(); };
$at('2026-12-14 04:00:00');
ck('engage: Lagos day is the HQ day', Engage::hqToday() === '2026-12-14');

/* ── The queue: two people, a reserve ──────────────────────────────── */
$ed = 'editor.' . $sfx . '@av.test'; $bk = 'backup.' . $sfx . '@av.test';
$r = Engage::addAffirmation('I am', '', '', $ed);
ck('engage: a declaration has to say something', !$r['ok'] && isset($r['errors']['body']));
$r = Engage::addAffirmation('I am a builder of my community, and today I finish what I start.', '2026-12-13', '', $ed);
ck('engage: a day that has passed is refused', !$r['ok'] && isset($r['errors']['publish_on']));
$a1 = Engage::addAffirmation('I am a builder of my community, and today I finish what I start.', '2026-12-14', '', $ed)['affirmation'];
ck('engage: a new declaration is a draft', $a1['status'] === 'draft');
$own = Engage::approveAffirmation($a1['id'], $ed);
ck('engage: nobody approves what they wrote', !$own['ok'] && ($own['code'] ?? '') === 'own');
ck('engage: …even with different capitals', !Engage::approveAffirmation($a1['id'], strtoupper($ed))['ok']);
ck('engage: the backup approves it', Engage::approveAffirmation($a1['id'], $bk)['ok']);
$dup = Engage::addAffirmation('I speak life over my centre and the people in it, today and every day.', '2026-12-14', '', $bk)['affirmation'];
$dd = Engage::approveAffirmation($dup['id'], $ed);
ck('engage: two declarations cannot be approved for one day', !$dd['ok'] && str_contains($dd['error'], 'already approved for 2026-12-14'));
$res1 = Engage::addAffirmation('I am calm under pressure and I keep my word to the people who rely on me.', '', '', $bk)['affirmation'];
$res2 = Engage::addAffirmation('I choose discipline over drift, and service over noise, in everything I do today.', '', '', $bk)['affirmation'];
Engage::approveAffirmation($res1['id'], $ed); Engage::approveAffirmation($res2['id'], $ed);

/* ── Editions: fixed once; the reserve covers a gap ─────────────────── */
$e14 = Engage::edition('2026-12-14');
ck('engage: the scheduled declaration is the day’s edition', $e14 && $e14['id'] === $a1['id'] && $e14['source'] === 'scheduled');
$db->prepare('UPDATE engage_affirmations SET body = ? WHERE id = ?')->execute(['changed underneath', $a1['id']]);
$db->prepare("UPDATE engage_affirmations SET status = 'retired' WHERE id = ?")->execute([$a1['id']]);
ck('engage: once fixed, the edition is the same for the rest of the day', Engage::edition('2026-12-14')['id'] === $a1['id']);
$e15 = Engage::edition('2026-12-15');
ck('engage: a day with nothing scheduled takes the reserve (the editor is away)', $e15 && $e15['source'] === 'reserve');
$e16 = Engage::edition('2026-12-16');
ck('engage: the next gap takes the OTHER reserve, used longest ago', $e16 && $e16['id'] !== $e15['id']);
$e17 = Engage::edition('2026-12-17');
ck('engage: then cycles back to the first', $e17 && $e17['id'] === $e15['id']);
$h = Engage::health();
ck('engage: health says the runway is short and the reserve is low', $h['runway'] === 0 && $h['reserve'] === 2 && count($h['warnings']) >= 2);
$edited = Engage::editAffirmation($res1['id'], 'I am calm under pressure, and I keep my word to everyone who relies on me.', '', '', $ed);
ck('engage: editing an approved declaration sends it back to draft', $edited['ok'] && $edited['affirmation']['status'] === 'draft');

/* The publishers are warned once a day, both of them. */
putenv('AV_ENGAGE_PUBLISHERS=' . $ed . ', ' . $bk . ', not-an-email');
ck('engage: publishers are read from the setting, invalid ones dropped', Engage::publishers() === [$ed, $bk]);
Engage::warnPublishers();
ck('engage: the warning is recorded for today, so it goes once', (string) Database::metaGet('engage_warned_on') === '2026-12-14');
ck('engage: a second warning the same day sends nothing', Engage::warnPublishers() === 0);

/* ── Members and their settings ─────────────────────────────────────── */
$mk = static function (string $name, string $tz, string $phone = '') use ($db, $sfx): int {
    $db->prepare("INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, 'x', 'member', 'active')")->execute([$name, strtolower($name) . '.' . $sfx . '@av.test']);
    $id = (int) $db->lastInsertId();
    Prefs::setTimezone($id, $tz);
    MemberRoster::ensure();
    $db->prepare('INSERT INTO member_profiles (user_id, phone, joined_on) VALUES (?, ?, ?)')->execute([$id, $phone, '2026-12-14']);
    return $id;
};
$lagos = $mk('Lagosian', 'Africa/Lagos', '0803 123 4567');
$ny = $mk('Newyorker', 'America/New_York', '+1 212 555 0100');
$nophone = $mk('Nophone', 'Africa/Lagos');
Engage::$only = [$lagos, $ny, $nophone];   // members left by other test files are not ours to message
$r = Engage::savePrefs($nophone, ['channels' => ['sms']]);
ck('engage: SMS without a phone on record is refused, and says why', !$r['ok'] && str_contains($r['errors']['channels'] ?? '', 'phone'));
ck('engage: a bad time is refused', !Engage::savePrefs($lagos, ['affirm_at' => '7am'])['ok']);
ck('engage: a pause longer than six months is refused', !Engage::savePrefs($lagos, ['paused_until' => '2027-12-01'])['ok']);
ck('engage: on the live site the affirmation is on by default (ADR 0156)', (new ReflectionProperty('Engage', 'affirmDefault'))->getDefaultValue() === '1');
Engage::$affirmDefault = '1';
ck('engage: defaults: email on, affirmation on, digest on (ADR 0156)', Engage::prefs($nophone)['channels'] === ['email'] && Engage::prefs($nophone)['affirm'] && Engage::prefs($nophone)['digest']);
Engage::savePrefs($nophone, ['affirm' => false]);
ck('engage: a member who turned the affirmation off keeps it off', !Engage::prefs($nophone)['affirm']);
Prefs::set($nophone, Engage::PREF_AFFIRM, '0');   /* back to off, as this member was before */
Engage::$affirmDefault = '0';
ck('engage: a member with a phone who never chose gets WhatsApp as well as email (ADR 0150)', Engage::prefs($lagos)['channels'] === ['email', 'whatsapp']);
ck('engage: a member with no phone gets email only', Engage::prefs($nophone)['channels'] === ['email']);
$wa = EngageChannels::waBody(['text' => 'Hello', 'url' => 'https://x.test/a', 'wa_stop' => Engage::stopUrl($lagos, 'whatsapp')]);
ck('engage: no WhatsApp carries a stop link; the template tells members to use their portal (ADR 0161)', !str_contains($wa, 'To stop') && !str_contains($wa, 'engage-stop.php') && str_contains(EngageChannels::WA_BODY, 'You can change what you receive in your member portal.'));
parse_str((string) parse_url(Engage::stopUrl($lagos, 'whatsapp'), PHP_URL_QUERY), $wq);
$s = Engage::stop($wq['t'], 'whatsapp');
ck('engage: the WhatsApp stop link turns WhatsApp off and keeps email', $s['ok'] && Engage::prefs($lagos)['channels'] === ['email']);
Engage::savePrefs($lagos, ['channels' => []]);
ck('engage: a member who turned everything off is not switched back on', Engage::prefs($lagos)['channels'] === []);
Engage::savePrefs($lagos, ['channels' => ['sms'], 'affirm' => true, 'affirm_at' => '06:00']);
Engage::savePrefs($ny, ['channels' => ['whatsapp'], 'affirm' => true, 'affirm_at' => '07:00']);

/* ── The transport: Termii refuses, Africa's Talking accepts; Kapso accepts ── */
$calls = [];
EngageChannels::$transport = static function (string $m, string $url, array $h, string $body) use (&$calls): array {
    $calls[] = ['url' => $url, 'headers' => $h, 'body' => $body];
    if (str_contains($url, 'termii')) return ['status' => 400, 'body' => '{"code":"fail","message":"Insufficient balance"}', 'error' => ''];
    if (str_contains($url, 'africastalking')) return ['status' => 201, 'body' => '{"SMSMessageData":{"Recipients":[{"statusCode":101,"messageId":"ATX1","status":"Success"}]}}', 'error' => ''];
    if (str_contains($url, 'kapso')) return ['status' => 200, 'body' => '{"messages":[{"id":"wamid.1"}]}', 'error' => ''];
    return ['status' => 500, 'body' => '', 'error' => 'unexpected'];
};
ck('engage: with no keys SMS and WhatsApp are off', !EngageChannels::available('sms') && !EngageChannels::available('whatsapp'));
putenv('AV_TERMII_API_KEY=tk'); putenv('AV_TERMII_SENDER_ID=Afrovangrd'); putenv('AV_AT_USERNAME=av'); putenv('AV_AT_API_KEY=ak');
putenv('AV_KAPSO_API_KEY=kk'); putenv('AV_KAPSO_PHONE_NUMBER_ID=123');
ck('engage: auto tries Termii, then Africa’s Talking', EngageChannels::smsProviders() === ['termii', 'africastalking']);
putenv('AV_SMS_PROVIDER=africastalking');
ck('engage: a chosen provider is the only one', EngageChannels::smsProviders() === ['africastalking']);
putenv('AV_SMS_PROVIDER=auto');

ck('engage: a Nigerian number typed locally becomes +234', EngageChannels::e164('0803 123 4567') === '+2348031234567');
ck('engage: a short or local-foreign number is refused', EngageChannels::e164('12345') === null && EngageChannels::e164('212 555 0100') === null);
$long = EngageChannels::smsText(['text' => str_repeat('Rise and build. ', 60), 'url' => 'https://afrovanguard.org.ng/portal/']);
ck('engage: an SMS stays inside three segments and keeps its link', mb_strlen($long) <= EngageChannels::SMS_MAX && str_ends_with($long, ' https://afrovanguard.org.ng/portal/'));
ck('engage: a WhatsApp parameter has no new lines or runs of spaces', EngageChannels::waParam("a\n\nb    c\t") === 'a b c');

/* ── 05:00 Lagos: the edition is fixed; nobody's time has come yet ────── */
$db->exec('DELETE FROM engage_editions'); $db->exec("UPDATE engage_affirmations SET used_on = ''");
$a2 = Engage::addAffirmation('I lift others as I rise, and I leave every place better than I found it.', '2026-12-14', '', $ed)['affirmation'];
Engage::approveAffirmation($a2['id'], $bk);
$t = Engage::cronTick();
ck('engage: at 05:00 Lagos the day’s edition is fixed', $t['edition'] === 'scheduled');
ck('engage: nothing sent before anyone’s chosen time', $t['affirm'] === 0);

/* 06:05 Lagos (05:05 UTC): the Lagos member’s 06:00 has come, but SMS waits for 08:00 (MTN drops night SMS). */
$at('2026-12-14 05:05:00');
$t = Engage::cronTick();
ck('engage: an SMS due at 06:00 waits: SMS goes 08:00–20:00 Lagos time', $t['affirm'] === 0 && $calls === []);
/* 08:05 Lagos (07:05 UTC); New York is at 02:05. */
$at('2026-12-14 07:05:00');
$t = Engage::cronTick();
$sms = array_values(array_filter($calls, static fn($c) => str_contains($c['url'], 'sms') || str_contains($c['url'], 'messaging')));
ck('engage: the Lagos member gets it by SMS once the SMS window opens', $t['affirm'] === 1);
ck('engage: Termii was tried first and refused; Africa’s Talking carried it', count($sms) === 2 && str_contains($sms[0]['url'], 'termii') && str_contains($sms[1]['url'], 'api.africastalking.com/version1/messaging'));
$row = $db->query("SELECT * FROM engage_sends WHERE user_id = $lagos AND channel = 'sms'")->fetch(PDO::FETCH_ASSOC);
ck('engage: the send is logged as delivered, by Africa’s Talking', $row && (int) $row['ok'] === 1 && $row['provider'] === 'africastalking');
parse_str($sms[1]['body'], $atForm);
ck('engage: Africa’s Talking gets the number in +234 form and the declaration', ($atForm['to'] ?? '') === '+2348031234567' && str_contains($atForm['message'] ?? '', 'I lift others as I rise'));
ck('engage: …with its key in the apiKey header', in_array('apiKey: ak', $sms[1]['headers'], true));
$n = count($calls);
Engage::cronTick();
ck('engage: a second tick sends nothing twice', count($calls) === $n);

/* 07:05 in New York (12:05 UTC): the New Yorker gets the SAME edition, by WhatsApp.
   (Not an invitation day for them here: the plain affirmation is what this part checks.) */
Prefs::set($ny, Engage::PREF_COI, (string) json_encode(['n' => 0, 'last' => '', 'since' => '2099-01-01', 'rest' => '2099-01-01']));
$at('2026-12-14 12:05:00');
Engage::cronTick();
$wa = array_values(array_filter($calls, static fn($c) => str_contains($c['url'], 'kapso')));
$waBody = json_decode($wa[0]['body'] ?? '{}', true);
ck('engage: New York gets it at 07:00 THEIR time, by WhatsApp', count($wa) === 1 && str_contains($wa[0]['url'], '/v24.0/123/messages'));
ck('engage: the WhatsApp sent carries no stop link (ADR 0161)', !str_contains((string) ($waBody['template']['components'][0]['parameters'][1]['text'] ?? ''), 'To stop WhatsApp messages: ') && !str_contains((string) ($waBody['template']['components'][0]['parameters'][1]['text'] ?? ''), 'engage-stop.php'));
ck('engage: WhatsApp sends the approved template with two parameters', ($waBody['type'] ?? '') === 'template' && count($waBody['template']['components'][0]['parameters'] ?? []) === 2
    && str_contains($waBody['template']['components'][0]['parameters'][1]['text'] ?? '', 'I lift others as I rise'));
ck('engage: the WhatsApp copy carries today\'s action too, not only the statement (ADR 0109)', str_contains($waBody['template']['components'][0]['parameters'][1]['text'] ?? '', 'Today’s action:'));
ck('engage: …to the number without its plus, with the Kapso key header', ($waBody['to'] ?? '') === '12125550100' && in_array('X-API-Key: kk', $wa[0]['headers'], true));

/* A pause, and a setting turned off just before sending, are respected. */
$at('2026-12-15 05:05:00');
Engage::savePrefs($lagos, ['paused_until' => '2026-12-15']);
$n = count($calls); Engage::cronTick();
$smsNow = count(array_filter(array_slice($calls, $n), static fn($c) => !str_contains($c['url'], 'kapso')));
ck('engage: nothing to a member who has paused', $smsNow === 0);
Engage::savePrefs($lagos, ['paused_until' => '']);
Engage::savePrefs($lagos, ['affirm' => false]);
$n = count($calls); Engage::cronTick();
ck('engage: nothing after turning the affirmation off, though it was on yesterday', count(array_filter(array_slice($calls, $n), static fn($c) => !str_contains($c['url'], 'kapso'))) === 0);

/* ── The stop link ─────────────────────────────────────────────────── */
Engage::savePrefs($ny, ['affirm' => true]);
$url = Engage::stopUrl($ny, 'affirm');
parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
ck('engage: a stop link with the wrong key does nothing', !Engage::stop($ny . '.' . str_repeat('0', 32), 'affirm')['ok'] && Engage::prefs($ny)['affirm']);
ck('engage: a stop link for another member does nothing', !Engage::stop($lagos . '.' . explode('.', $q['t'])[1], 'affirm')['ok']);
$s = Engage::stop($q['t'], 'affirm');
ck('engage: the right link stops the affirmation, without signing in', $s['ok'] && !Engage::prefs($ny)['affirm']);
ck('engage: an unknown "what" is refused', !Engage::stop($q['t'], 'everything')['ok']);

/* ── Onboarding: one step a tick, in order, once ───────────────────── */
$db->exec("DELETE FROM engage_sends WHERE kind = 'onboard'");
Database::metaSet('engage_onboarding_from', '2026-12-01');
$at('2026-12-14 08:00:00');
Engage::cronTick();
$steps = static fn(int $uid) => $db->query("SELECT ref FROM engage_sends WHERE kind = 'onboard' AND channel = 'portal' AND user_id = $uid ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
ck('engage: on joining day, the welcome — and only the welcome', $steps($nophone) === ['d0']);
$bell = $db->query("SELECT title FROM user_notifications WHERE user_id = $nophone AND dedupe_key = 'onboard:d0'")->fetchColumn();
ck('engage: it reaches the member’s bell', $bell === 'Welcome to Afrovanguard');
$at('2026-12-17 08:00:00'); Engage::cronTick(); Engage::cronTick();
ck('engage: day 3: day 1 and day 3 follow, one per tick', $steps($nophone) === ['d0', 'd1', 'd3']);
Engage::cronTick();
ck('engage: and nothing more until day 7', $steps($nophone) === ['d0', 'd1', 'd3']);
Engage::savePrefs($nophone, ['onboarding' => false]);
$at('2026-12-21 08:00:00'); Engage::cronTick();
ck('engage: turning onboarding off stops the series', $steps($nophone) === ['d0', 'd1', 'd3']);
Database::metaSet('engage_onboarding_from', '2026-12-20');
Engage::savePrefs($nophone, ['onboarding' => true]);
Engage::cronTick();
ck('engage: members who joined before the series began are not sent it', $steps($nophone) === ['d0', 'd1', 'd3']);

/* ── The digest: built Friday, sent Monday only once approved ───────── */
$at('2026-12-18 08:00:00');   // Friday
$t = Engage::cronTick();
$d = Engage::digest('2026-12-21');
ck('engage: on Friday next Monday’s digest is built as a draft', $t['digest_built'] && $d && $d['status'] === 'draft');
ck('engage: a digest with no note from the team cannot be approved', !Engage::approveDigest($d['id'], $bk)['ok']);
Engage::editDigest($d['id'], $d['subject'], "Good morning, Vanguards.\n\nThree things this week.", $ed);
$at('2026-12-21 08:30:00');   // Monday 09:30 Lagos, unapproved
$t = Engage::cronTick();
ck('engage: an unapproved digest does not go out', $t['digest'] === 0);
Engage::savePrefs($lagos, ['digest' => false]);
Engage::approveDigest($d['id'], $bk);
$t = Engage::cronTick();
ck('engage: once approved, it goes out on Monday from 09:00 member time', $t['digest'] > 0 && $db->query("SELECT COUNT(*) FROM engage_sends WHERE kind = 'digest' AND user_id = $nophone AND channel = 'portal'")->fetchColumn() == 1);
ck('engage: a member who turned the digest off is not sent it', (int) $db->query("SELECT COUNT(*) FROM engage_sends WHERE kind = 'digest' AND user_id = $lagos")->fetchColumn() === 0);

/* ── Birthdays: a WhatsApp greeting, always (ADR 0109) ───────────────── */
$bdayU = $mk('Birthdaygirl', 'Africa/Lagos', '0805 222 3333');   // channels: email only, the default
$bdayP = $mk('Pausedbday', 'Africa/Lagos', '0805 444 5555');
Birthdays::set($bdayU, '12-22'); Birthdays::set($bdayP, '12-22'); Birthdays::set($nophone, '12-22');
Engage::savePrefs($bdayP, ['paused_until' => '2026-12-30']);
Engage::$only = [$lagos, $ny, $nophone, $bdayU, $bdayP];
/* Already at this member's weekly WhatsApp cap: the birthday still goes. */
for ($i = 0; $i < 5; $i++) $db->prepare("INSERT INTO engage_sends (kind, ref, user_id, channel, ok, attempts, sent_at) VALUES ('test', ?, ?, 'whatsapp', 1, 1, ?)")->execute(['cap' . $i, $bdayU, '2026-12-20 10:00:00']);
$at('2026-12-22 06:30:00');   // 07:30 Lagos: too early
$calls = [];
$t = Engage::cronTick();
ck('birthday: nothing before 08:00 their time', $t['birthday'] === 0);
$at('2026-12-22 07:10:00');   // 08:10 Lagos
$t = Engage::cronTick();
$wa = array_values(array_filter($calls, static fn($c) => str_contains($c['url'], 'kapso') && str_contains($c['body'], 'Happy birthday')));
ck('birthday: a WhatsApp greeting goes on the day, though they chose email only and are at their weekly cap', $t['birthday'] === 1 && count($wa) === 1 && str_contains($wa[0]['body'], '2348052223333'));
ck('birthday: it names them', str_contains($wa[0]['body'] ?? '', 'Happy birthday, Birthdaygirl'));
ck('birthday: not to a member with no phone, nor one who paused messages', (int) $db->query("SELECT COUNT(*) FROM engage_sends WHERE kind = 'birthday' AND user_id IN ($nophone, $bdayP)")->fetchColumn() === 0);
$at('2026-12-22 12:00:00');
$t = Engage::cronTick();
ck('birthday: once', $t['birthday'] === 0 && (int) $db->query("SELECT COUNT(*) FROM engage_sends WHERE kind = 'birthday' AND user_id = $bdayU")->fetchColumn() === 1);
$at('2026-12-23 09:00:00');
ck('birthday: not the next day', Engage::cronTick()['birthday'] === 0);
Birthdays::set($nophone, '');

/* Team directory rows (lib/people.php): one with no member account, one inactive, one that is a member,
   and a member who has passed (ADR 0117), who is never greeted. */
if (!function_exists('av_team_ensure')) require_once AV_ROOT . '/lib/people.php';
av_team_ensure($db);
$lateU = $mk('Remembered', 'Africa/Lagos', '0805 666 7777');
$teamRow = static function (string $name, string $email, int $active, int $late) use ($db): int {
    $db->prepare("INSERT INTO team (name, email, active, late) VALUES (?,?,?,?)")->execute([$name, $email, $active, $late]);
    return (int) $db->lastInsertId();
};
$tOnly = $teamRow('Teamonly Person', 'teamonly.' . $sfx . '@av.test', 1, 0);
$tGone = $teamRow('Inactive Person', 'inactive.' . $sfx . '@av.test', 0, 0);
$tMem = $teamRow('Birthdaygirl', 'birthdaygirl.' . $sfx . '@av.test', 1, 0);
$tLate = $teamRow('Remembered', 'remembered.' . $sfx . '@av.test', 1, 1);
$tLateOnly = $teamRow('Fondly Missed', 'fondly.' . $sfx . '@av.test', 1, 1);
/* A directory person whose site account (a learner, so not a member) holds their phone. */
$db->prepare("INSERT INTO lms_users (name, email, password_hash, role, status) VALUES ('Phoneteam Person', ?, 'x', 'learner', 'active')")->execute(['phoneteam.' . $sfx . '@av.test']);
$learner = (int) $db->lastInsertId();
$db->prepare('INSERT INTO member_profiles (user_id, phone) VALUES (?, ?)')->execute([$learner, '0805 888 9999']);
$tPhone = $teamRow('Phoneteam Person', 'phoneteam.' . $sfx . '@av.test', 1, 0);
$db->prepare("INSERT INTO lms_users (name, email, password_hash, role, status) VALUES ('Kept Close', ?, 'x', 'learner', 'active')")->execute(['keptclose.' . $sfx . '@av.test']);
$learner2 = (int) $db->lastInsertId();
$db->prepare('INSERT INTO member_profiles (user_id, phone) VALUES (?, ?)')->execute([$learner2, '0805 111 2222']);
$tLatePhone = $teamRow('Kept Close', 'keptclose.' . $sfx . '@av.test', 1, 1);
Engage::$only = [$lagos, $ny, $nophone, $bdayU, $bdayP, $lateU];

/* ── The season's greeting: every member with a phone, by WhatsApp, on 25 December (ADR 0129) ── */
$at('2026-12-24 12:00:00');
ck('season: nothing before the day', (Engage::cronTick()['season'] ?? 0) === 0);
$at('2026-12-25 06:30:00');   // 07:30 Lagos: too early
ck('season: nothing before 08:00 their time', (Engage::cronTick()['season'] ?? 0) === 0);
$at('2026-12-25 07:10:00');   // 08:10 Lagos
/* Lagosian's WhatsApp already failed for good (a number WhatsApp refuses): they get the email instead. */
$db->prepare("INSERT INTO engage_sends (kind, ref, user_id, channel, ok, attempts, retry_at, code, sent_at) VALUES ('season', '2026', ?, 'whatsapp', 0, 1, '', '131026', ?)")->execute([$lagos, '2026-12-25 07:05:00']);
$calls = [];
$t = Engage::cronTick();
$wa = array_values(array_filter($calls, static fn($c) => str_contains($c['url'], 'kapso') && str_contains($c['body'], 'Season')));
ck('season: a WhatsApp greeting goes, though they chose email only and are at their weekly cap', ($t['season'] ?? 0) >= 1 && count(array_filter($wa, static fn($c) => str_contains($c['body'], '2348052223333'))) === 1);
ck('season: it names them and thanks them for the year', (bool) array_filter($wa, static fn($c) => str_contains($c['body'], 'Birthdaygirl') && str_contains($c['body'], 'Thank you for every step')));
ck('season: no religious words', !preg_match('/\b(amen|pray|prayer|blessed|bless|god|lord)\b/i', implode(' ', array_column($wa, 'body'))));
$sent = static fn(int $u, string $ch): int => (int) $db->query("SELECT COUNT(*) FROM engage_sends WHERE kind = 'season' AND user_id = $u AND channel = '$ch'")->fetchColumn();
ck('season: a member with no phone gets it by email and the bell', $sent($nophone, 'email') === 1 && $sent($nophone, 'portal') === 1);
ck('season: a member who paused messages still gets it', $sent($bdayP, 'whatsapp') === 1 && $sent($bdayP, 'portal') === 1);
ck('season: everyone gets the bell', $sent($bdayU, 'portal') === 1);
ck('season: a member WhatsApp cannot reach gets the email instead', $sent($lagos, 'email') === 1 && $sent($lagos, 'whatsapp') === 1);
ck('season: a member WhatsApp reached gets no email as well', $sent($bdayU, 'email') === 0);
$sm = Engage::seasonMessage($bdayU, '2026');
ck('season: no deadline and no "rest" in the greeting; the love line closes it', !preg_match('/\bby \w+day\b|January|\brest\b/i', $sm['text']) && str_contains($sm['text'], 'Carry the love of this season into 2027'));
$tSent = static fn(int $id, string $ch = ''): int => (int) $db->query("SELECT COUNT(*) FROM engage_sends WHERE kind = 'season_team' AND user_id = $id" . ($ch !== '' ? " AND channel = '$ch'" : ''))->fetchColumn();
$remember = array_values(array_filter($calls, static fn($c) => str_contains($c['body'], '2348056667777')));
ck('season: someone who has passed: their family gets a remembrance, not a greeting', count($remember) === 1 && str_contains($remember[0]['body'], 'To the family of Remembered') && !str_contains($remember[0]['body'], 'Season'));
ck('season: …with no gift and no portal bell', !str_contains($remember[0]['body'] ?? '', 'gift') && $sent($lateU, 'portal') === 0);
ck('season: a directory entry who has passed is remembered by email to their family', $tSent($tLateOnly, 'email') === 1);
$keptWa = array_values(array_filter($calls, static fn($c) => str_contains($c['body'], '2348051112222')));
ck('season: a directory entry who has passed, with a phone: their family gets the remembrance by WhatsApp', count($keptWa) === 1 && str_contains($keptWa[0]['body'], 'To the family of Kept Close') && !str_contains($keptWa[0]['body'], 'Season'));
ck('season: a directory person with a phone on their account gets WhatsApp', $tSent($tPhone, 'whatsapp') === 1 && (bool) array_filter($calls, static fn($c) => str_contains($c['body'], '2348058889999')) && $tSent($tPhone, 'email') === 0);
ck('season: someone in the team directory with no member account gets it by email', $tSent($tOnly) === 1);
ck('season: not to an inactive directory entry', $tSent($tGone) === 0);
ck('season: a directory entry who is a member gets the member greeting only', $tSent($tMem) === 0);
$at('2026-12-25 15:00:00');
Engage::cronTick();
ck('season: once, and a member further west gets theirs at 08:00 their time', $sent($ny, 'whatsapp') === 1 && $sent($bdayU, 'whatsapp') === 1 && $sent($nophone, 'email') === 1);
ck('season: the directory greeting goes once', $tSent($tOnly) === 1);
/* WhatsApp's daily tier is spent: a member still to be greeted gets it by email today, not never. */
$late2 = $mk('Lastinline', 'Africa/Lagos', '0805 444 5555');
Engage::$only[] = $late2;
putenv('AV_ENGAGE_WA_DAILY=1');
Engage::cronTick();
putenv('AV_ENGAGE_WA_DAILY');
ck('season: once WhatsApp’s daily tier is spent, the rest get it by email the same day', $sent($late2, 'email') === 1 && $sent($late2, 'whatsapp') === 0 && $sent($late2, 'portal') === 1);
/* The mail server refusing our login (Gmail: "Too many login attempts") is ours to retry, after a pause. */
$blocked = ['ok' => false, 'error' => 'smtp(starttls:587): SMTP Error: Could not authenticate. Password command failed Too many login attempts'];
Database::metaSet('engage_pause_email', '0');
ck('smtp: a refused login is the server, not the address', EngageGuard::smtpBlocked($blocked) && !EngageGuard::smtpBlocked(['ok' => false, 'error' => 'No email address.']));
ck('smtp: it is tried again after a pause, and email pauses meanwhile', EngageGuard::after('email', $blocked, 1) !== '' && EngageGuard::pausedUntil('email') > Engage::nowTs());
ck('smtp: …up to its own limit', EngageGuard::after('email', $blocked, EngageGuard::SMTP_ATTEMPTS) === '' && EngageGuard::after('email', ['ok' => false, 'error' => 'No email address.'], 1) === '');
ck('smtp: no email goes while paused', !EngageGuard::emailGate());
Database::metaSet('engage_pause_email', '0');
putenv('AV_ENGAGE_EMAIL_PER_TICK=1'); EngageGuard::$emailTick = 0;
ck('smtp: at most the per-run share of emails goes in one run', EngageGuard::emailGate() && !EngageGuard::emailGate());
putenv('AV_ENGAGE_EMAIL_PER_TICK'); EngageGuard::$emailTick = 0;
/* A directory greeting the server refused before this rule (logged as final) is queued again and sent. */
$tSmtp = $teamRow('Lockedout Person', 'lockedout.' . $sfx . '@av.test', 1, 0);
$db->prepare("INSERT INTO engage_sends (kind, ref, user_id, channel, ok, attempts, error, code, retry_at, sent_at) VALUES ('season_team', '2026', ?, 'email', 0, 3, ?, '', '', ?)")
   ->execute([$tSmtp, $blocked['error'], '2026-12-25 15:00:00']);
Engage::cronTick();
$sm = $db->query("SELECT ok, attempts, code FROM engage_sends WHERE kind = 'season_team' AND user_id = $tSmtp AND channel = 'email'")->fetch(PDO::FETCH_ASSOC);
ck('smtp: a refusal logged before is queued again and sent', (int) $sm['attempts'] === 4);
/* Paused: the directory sender waits instead of logging in again every run. */
$tWait = $teamRow('Patient Person', 'patient.' . $sfx . '@av.test', 1, 0);
Database::metaSet('engage_pause_email', (string) (Engage::nowTs() + 600));
Engage::cronTick();
ck('smtp: while email is paused, the directory sender does not try', $tSent($tWait) === 0);
Database::metaSet('engage_pause_email', '0');
$db->exec("DELETE FROM team WHERE id IN ($tSmtp, $tWait)");
$at('2026-12-26 09:00:00');
ck('season: not the next day', (Engage::cronTick()['season'] ?? 0) === 0);

$db->exec("DELETE FROM team WHERE id IN ($tOnly, $tGone, $tMem, $tLate, $tLateOnly, $tPhone, $tLatePhone)");
$db->exec("DELETE FROM member_profiles WHERE user_id IN ($learner, $learner2)"); $db->exec("DELETE FROM lms_users WHERE id IN ($learner, $learner2)");

/* ── The daily affirmation goes on WhatsApp every day, outside the weekly cap (ADR 0155) ── */
$at('2026-12-27 12:05:00');
Engage::savePrefs($ny, ['channels' => ['whatsapp'], 'affirm' => true, 'affirm_at' => '07:00', 'paused_until' => '']);
/* A quiet member (weekly on email, Mondays) on a Sunday: WhatsApp still goes. */
Prefs::set($ny, Engage::PREF_COI, '');   /* invitation days again from here */
EngageLevels::ensure();
$lvlWas = EngageLevels::get($ny);
$db->prepare('DELETE FROM engage_levels WHERE user_id = ?')->execute([$ny]);
$db->prepare("INSERT INTO engage_levels (user_id, level) VALUES (?, 'dormant')")->execute([$ny]);
$db->prepare("DELETE FROM engage_sends WHERE user_id = ? AND channel = 'whatsapp'")->execute([$ny]);
Database::metaSet('engage_levels_day', '2026-12-27');   /* keep this level through the run */
$quietNow = EngageLevels::levelOf($ny);
$capW = (int) (EngageLevels::policy(EngageLevels::levelOf($ny))['paid'] ?? 2);
for ($i = 0; $i < $capW; $i++) $db->prepare("INSERT INTO engage_sends (kind, ref, user_id, channel, ok, attempts, error, code, retry_at, sent_at) VALUES ('bcast', ?, ?, 'whatsapp', 1, 1, '', '', '', ?)")
    ->execute(['cap' . $i . $sfx, $ny, gmdate('Y-m-d H:i:s', Engage::nowTs() - (3 + $i) * 3600)]);
$n = count($calls); Engage::cronTick();
$waAff = $db->query("SELECT ok FROM engage_sends WHERE kind = 'affirm' AND user_id = $ny AND channel = 'whatsapp' AND ref = '2026-12-27'")->fetchColumn();
ck('daily wa: …even a quiet member, on a day their email copy is skipped', (new DateTimeImmutable('2026-12-27'))->format('D') === 'Sun' && $quietNow === 'dormant' && EngageLevels::levelOf($ny) === 'dormant');
ck('daily wa: a member past the weekly WhatsApp cap still gets the day’s affirmation on WhatsApp', (string) $waAff === '1' && count(array_filter(array_slice($calls, $n), static fn($c) => str_contains($c['url'], 'kapso'))) === 1);
$lastWa = (string) (array_values(array_filter(array_slice($calls, $n), static fn($c) => str_contains($c['url'], 'kapso')))[0]['body'] ?? '');
$nudge = Engage::coiNudge($ny, '2026-12-27');
ck('coi drive: the WhatsApp link comes with its label, “Ask for your place:” when no circle has room', str_contains($lastWa, '👉 Ask for your place: http') || str_contains($lastWa, '👉 Ask for your place: /portal/go.php'));
ck('coi drive: a member in no circle is asked to join one in the daily WhatsApp, by name', $nudge !== '' && str_contains($nudge, 'Newyorker') && str_contains($lastWa, 'Newyorker'));
/* Personal: a circle that fits them, with a seat, named with its Lead and seats left (ADR 0157). */
Circles::ensure();
$leadP = $mk('Tobi Leadperson', 'Africa/Lagos', '');
$db->prepare("INSERT INTO circles (name, lead_id, level, segment, meets, status, created_at) VALUES (?, ?, '', ?, 'Saturdays at 10:00', 'open', ?)")
   ->execute(['Circle Fit ' . $sfx, $leadP, Mentorship::segmentOf($ny), '2026-12-01 00:00:00']);
$fitId = (int) $db->lastInsertId();
$db->prepare("INSERT INTO circles (name, lead_id, level, segment, status, created_at) VALUES (?, ?, '', ?, 'open', ?)")
   ->execute(['Circle Full ' . $sfx, $leadP, Mentorship::segmentOf($ny), '2026-12-02 00:00:00']);
$fullId = (int) $db->lastInsertId();
for ($i = 0; $i < Circles::size(); $i++) $db->prepare("INSERT INTO circle_members (circle_id, user_id, status) VALUES (?, ?, 'active')")->execute([$fullId, 900000 + $i]);
MemberSetup::setTitle($ny, 'Mr'); MemberSetup::setTitle($leadP, 'Mrs');
$lines = []; $full = false;
foreach (['2026-12-27', '2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31', '2027-01-01'] as $d) { $l = Engage::coiNudge($ny, $d); $lines[] = $l; if (str_contains($l, 'Circle Full ' . $sfx)) $full = true; }
$named = array_filter($lines, static fn($l) => str_contains($l, 'Mr. Newyorker'));
$fit = array_filter($lines, static fn($l) => str_contains($l, 'Circle Fit ' . $sfx) && str_contains($l, 'Mrs. Tobi') && str_contains($l, 'seats left') && str_contains($l, 'Saturdays at 10:00'));
ck('coi drive: the invitation never ranks the member (no “your level”)', !array_filter($lines, static fn($l) => stripos($l, 'level') !== false));
ck('coi drive: the member is greeted with their title, every day', count($named) === count($lines));
ck('coi drive: the line names a circle that fits them, its Lead with her title, the seats and when it meets', $fit !== []);
$inv = Engage::coiInvite($ny, '2027-02-10');
/* Tailored to the member (ADR 0159): their goal's next step, a greeting that fits them, a circle whose focus matches their work. */
$db->prepare("INSERT INTO circles (name, lead_id, level, segment, focus, meets, status, created_at) VALUES (?, ?, '', ?, 'farming', 'Fridays', 'open', ?)")
   ->execute(['Circle Farm ' . $sfx, $leadP, Mentorship::segmentOf($ny), '2026-12-03 00:00:00']);
$farmId = (int) $db->lastInsertId();
$base = ['first' => 'Newyorker', 'engagement' => 'active', 'step' => '', 'project' => '', 'track' => '', 'months' => 0, 'birthday_week' => false];
$farm = 0; $stepSeen = false;
foreach (['2026-12-27', '2026-12-28', '2026-12-29', '2026-12-30'] as $d) {
    $l = Engage::coiInvite($ny, $d, ['step' => 'Register my farming cooperative'] + $base)['line'];
    if (str_contains($l, 'Circle Farm ' . $sfx)) $farm++;
    if (str_contains($l, '“Register my farming cooperative”')) $stepSeen = true;
}
ck('tailored: a circle whose focus matches the member’s goal is offered first', $farm === 4);
ck('tailored: the next step of their own goal is named', $stepSeen);
$quiet = Engage::coiInvite($ny, '2027-02-10', ['engagement' => 'dormant'] + $base)['line'];
$newM = Engage::coiInvite($ny, '2027-02-10', ['engagement' => 'new'] + $base)['line'];
$bday = Engage::coiInvite($ny, '2027-02-10', ['birthday_week' => true] + $base)['line'];
ck('tailored: a member who has gone quiet is told they were missed', str_starts_with($quiet, 'We’ve missed you, Mr. Newyorker!'));
ck('tailored: a new member is welcomed, and greeted by name once', str_starts_with($newM, 'Welcome to Afrovanguard, Mr. Newyorker!') && substr_count($newM, 'Newyorker') === 1);
ck('tailored: birthday week comes first', str_starts_with($bday, 'Happy birthday week, Mr. Newyorker!'));
/* The holiday season (ADR 0160). */
$hol = Engage::coiInvite($ny, '2026-12-30', ['engagement' => 'dormant'] + $base);
$ny1 = Engage::coiInvite($ny, '2027-01-02', $base);
ck('festive: holidays greeting, still saying we missed them, and the new-year line', str_starts_with($hol['line'], 'Happy holidays, Mr. Newyorker! We’ve missed you.') && str_contains($hol['line'], 'start 2027 with a circle of people in your corner') && str_starts_with($hol['subject'], 'Happy holidays, Mr. Newyorker!'));
ck('festive: Happy New Year in early January', str_starts_with($ny1['line'], 'Happy New Year, Mr. Newyorker!') && str_contains($ny1['line'], 'Start 2027 with a circle'));
ck('festive: no religious words', !preg_match('/christ|bless|god|pray|church|mosque/i', $hol['line'] . $hol['subject'] . $ny1['line']));
ck('festive: none after the season', !str_contains(Engage::coiInvite($ny, '2027-02-10', $base)['line'], 'Happy'));
$db->prepare('DELETE FROM circles WHERE id = ?')->execute([$farmId]);
$am = new ReflectionMethod('Engage', 'affirmMessage'); $am->setAccessible(true);
$msgC = $am->invoke(null, ['day' => '2027-02-10', 'body' => 'I rise.', 'action_line' => '', 'card_url' => ''], $ny);
$waC = EngageChannels::waBody($msgC);
ck('split: on an invitation day the WhatsApp is the invitation and its labelled link only (ADR 0162)', str_contains($waC, '👉 Claim your seat: ') && !str_contains($waC, 'I rise.') && !str_contains($waC, 'affirmation') && mb_strlen($waC) < 420);
ck('split: …while the email still carries the affirmation', str_contains((string) $msgC['text'], 'I rise.'));
ck('split: …and the WhatsApp says which circle, with a seat', str_contains($waC, 'Circle Fit') && str_contains($waC, 'seat'));
ck('measure: the invitation link is tagged “coi” so its taps can be counted', str_contains((string) $msgC['url'], 'k=coi'));
Prefs::set($ny, Engage::PREF_COI, '');
$msgH = $am->invoke(null, ['day' => '2026-12-30', 'body' => 'I rise.', 'action_line' => '', 'card_url' => ''], $ny);
ck('whatsapp layout: in the holidays the greeting is in the title line only, not said twice', str_starts_with((string) $msgH['title'], 'Happy holidays, Mr. Newyorker!') && !str_contains(EngageChannels::waBody($msgH), 'Happy holidays'));
$longC = EngageChannels::waBody(['wa_after' => '✨ ' . str_repeat('A long affirmation that goes on. ', 60)] + $msgC);
ck('whatsapp layout: long words after the link give way, never the link', str_contains($longC, '👉 Claim your seat: ' . $msgC['url']) && str_ends_with($longC, '…'));

/* The button (ADR 0163): a real "Claim my seat" button once Meta approves av_circle_seat; until then, the link in the text. */
EngageTemplates::ensure();
$db->prepare('DELETE FROM engage_meta_templates WHERE name = ?')->execute([EngageChannels::WA_COI_TEMPLATE]);
$sendWa = static function (array $m) use (&$calls): array { $n = count($calls); EngageChannels::send('whatsapp', $m + ['phone' => '+1 212 555 0100']); return json_decode((string) ($calls[$n]['body'] ?? '{}'), true) ?: []; };
$plain = $sendWa($msgC);
ck('button: until Meta approves it, the invitation goes with the link in the text', ($plain['template']['name'] ?? '') !== EngageChannels::WA_COI_TEMPLATE && str_contains((string) ($plain['template']['components'][0]['parameters'][1]['text'] ?? ''), '👉 Claim your seat: '));
$db->prepare("INSERT INTO engage_meta_templates (name, status) VALUES (?, 'APPROVED')")->execute([EngageChannels::WA_COI_TEMPLATE]);
$btn = $sendWa($msgC);
$btnText = (string) ($btn['template']['components'][0]['parameters'][1]['text'] ?? '');
$btnQ = (string) ($btn['template']['components'][1]['parameters'][0]['text'] ?? '');
ck('button: once approved, it goes with av_circle_seat and a URL button', ($btn['template']['name'] ?? '') === EngageChannels::WA_COI_TEMPLATE && ($btn['template']['components'][1]['type'] ?? '') === 'button' && ($btn['template']['components'][1]['sub_type'] ?? '') === 'url');
ck('button: …the button carries the member’s own signed link, and the words carry no link', $btnQ !== '' && str_ends_with((string) $msgC['url'], '/portal/go.php?' . $btnQ) && !str_contains($btnText, 'http') && !str_contains($btnText, 'Claim your seat:') && str_contains($btnText, 'Circle Fit'));
ck('button: …and the link still opens the COI page when tapped', Engage::followTrack((function () use ($btnQ) { parse_str($btnQ, $q); return $q; })()) !== null);
$fullMsg = ['wa_button' => false] + $msgC;
ck('button: with no seat to claim, no button: the text link stays', ($sendWa($fullMsg)['template']['name'] ?? '') !== EngageChannels::WA_COI_TEMPLATE);
ck('button: the Studio preview shows the button', str_contains(EngageChannels::waPreview($msgC)['text'], '[ Claim my seat ]'));
$db->prepare('DELETE FROM engage_meta_templates WHERE name = ?')->execute([EngageChannels::WA_COI_TEMPLATE]);

/* The rhythm (ADR 0162): not the same ask every day. */
$rh = $mk('Rhythm', 'Africa/Lagos');
$due = static fn(string $d): bool => Engage::coiDue($rh, $d);
ck('rhythm: the first day is an invitation day, and asking again that day says the same', $due('2027-03-01') && $due('2027-03-01'));
ck('rhythm: …the next two days are not', !$due('2027-03-02') && !$due('2027-03-03'));
ck('rhythm: …the third day after is', $due('2027-03-04'));
ck('rhythm: each invitation day is logged once, for the dashboard', (int) $db->query("SELECT COUNT(*) FROM coi_invites WHERE user_id = $rh")->fetchColumn() === 2);
EngageLevels::record($rh, 'click', 'coi:2027-03-04');
ck('rhythm: a tap gives a week’s break', !$due('2027-03-07') && !$due('2027-03-10') && $due('2027-03-11'));
EngageLevels::record($rh, 'click', 'coi:2027-03-11');
ck('rhythm: two taps without joining: 30 days’ rest', !$due('2027-03-18') && !$due('2027-04-09') && $due('2027-04-10'));
foreach (['2027-04-13', '2027-04-16', '2027-04-19', '2027-04-22'] as $d) $due($d);
ck('rhythm: five invitations unanswered: 21 days’ rest, then it starts again', !$due('2027-04-25') && !$due('2027-05-12') && $due('2027-05-13'));
$rh2 = $mk('Rhythmtwo', 'Africa/Lagos');
ck('rhythm: an affirm-link tap is not an invitation tap', (EngageLevels::record($rh2, 'click', 'affirm:2027-03-01') || true) && Engage::coiDue($rh2, '2027-03-01'));
ck('coi drive: with a seat open, the button and WhatsApp label say “Claim your seat”', ($msgC['cta'] ?? '') === 'Claim your seat' && ($msgC['wa_cta'] ?? '') === '👉 Claim your seat:'
    && str_contains(EngageChannels::waBody($msgC + ['wa_stop' => 'S']), '👉 Claim your seat: ' . $msgC['url']));
ck('coi drive: the email goes out under the invitation, and its link opens the COI page', ($msgC['subject'] ?? '') === ($inv['subject'] ?? '-') && (function () use ($msgC) { parse_str((string) parse_url((string) $msgC['url'], PHP_URL_QUERY), $q); return str_ends_with((string) ($q['to'] ?? ''), '/portal/#find-a-circle'); })());
/* The page it lands on exists: the portal's Circle of Influence view, Find a circle tab. (/portal/coi never did.) */
ck('coi link: it lands on a part of the portal that exists', str_contains((string) file_get_contents(AV_ROOT . '/coi/_hub.php'), 'id="find-a-circle"') && str_contains((string) file_get_contents(AV_ROOT . '/portal/views/mentorship.php'), '_hub.php'));
ck('coi link: no message links to /portal/coi any more', !preg_match("~['\"]/portal/coi['\"]~", (string) file_get_contents(AV_ROOT . '/lib/Engage.php') . file_get_contents(AV_ROOT . '/lib/Accountability.php')));
$oldTo = 'https://afrovanguard.org.ng/portal/coi'; $oldUrl = Engage::trackUrl($ny, 'coi', '2026-12-30', $oldTo); parse_str((string) parse_url($oldUrl, PHP_URL_QUERY), $oldQ);
ck('coi link: an invitation already sent with the old address still lands on the COI page', Engage::followTrack($oldQ) === 'https://afrovanguard.org.ng/portal/#find-a-circle');
ck('coi link: /portal/coi itself forwards to the COI page', str_contains((string) file_get_contents(AV_ROOT . '/portal/coi/index.php'), "Location: /portal/#mentorship"));
ck('coi drive: the email subject invites them to the seat, by name', !str_contains((string) ($inv['line'] ?? ''), 'level') && str_starts_with((string) ($inv['subject'] ?? ''), 'Mr. Newyorker, a seat in Circle '));
ck('coi drive: a full circle is never offered', !$full);
ck('coi drive: the wording changes from day to day', count(array_unique($lines)) > 1);
$db->prepare('DELETE FROM circle_members WHERE circle_id = ?')->execute([$fullId]);
$db->prepare('DELETE FROM circles WHERE id IN (?, ?)')->execute([$fitId, $fullId]);
MemberSetup::setTitle($ny, '');
$db->prepare('DELETE FROM lms_users WHERE id = ?')->execute([$leadP]);
Circles::ensure();
$db->prepare("INSERT INTO circle_members (circle_id, user_id, status) VALUES (?, ?, 'active')")->execute([999000 + random_int(1, 999), $ny]);
ck('coi drive: a member already in a circle is not asked', Engage::coiNudge($ny) === '');
$db->prepare('DELETE FROM circle_members WHERE user_id = ? AND circle_id > 999000')->execute([$ny]);
$db->prepare("DELETE FROM engage_sends WHERE user_id = ? AND kind = 'bcast' AND ref LIKE ?")->execute([$ny, '%' . $sfx]);
$db->prepare("INSERT INTO engage_sends (kind, ref, user_id, channel, ok, attempts, error, code, retry_at, sent_at) VALUES ('bcast', ?, ?, 'whatsapp', 1, 1, '', '', '', ?)")
    ->execute(['one' . $sfx, $ny, gmdate('Y-m-d H:i:s', Engage::nowTs() - 7200)]);
$db->prepare('DELETE FROM engage_levels WHERE user_id = ?')->execute([$ny]);
if ($lvlWas) $db->prepare('INSERT INTO engage_levels (user_id, level) VALUES (?, ?)')->execute([$ny, $lvlWas['level']]);
$g = EngageGuard::check('whatsapp', $ny, 'active', new DateTimeImmutable('2026-12-27 14:00:00'), false);
ck('daily wa: the affirmations do not use up the weekly cap for other messages', $g['ok'] || $g['wait'] !== 'skip');
$db->prepare("DELETE FROM engage_sends WHERE user_id = ? AND kind = 'bcast' AND ref LIKE ?")->execute([$ny, '%' . $sfx]);

/* ── Measures ──────────────────────────────────────────────────────── */
$m = Engage::measures(30);
ck('engage: measures count editions and sends by kind and channel', $m['editions'] >= 1 && is_array($m['sends']) && $m['sends'] !== []);
/* ADR 0168: each row carries its commonest failure, with Meta's code in words. */
$wk = 'wy' . substr($sfx, 0, 6);
$ins = $db->prepare("INSERT INTO engage_sends (kind, ref, user_id, channel, ok, provider, error, sent_at, attempts, code) VALUES (?,?,?,?,0,'kapso',?,?,1,?)");
$now0 = gmdate('Y-m-d H:i:s');
$ins->execute([$wk, 'a', -1, 'whatsapp', 'HTTP 400 Payment issue', $now0, '131042']);
$ins->execute([$wk, 'b', -2, 'whatsapp', 'HTTP 400 Payment issue', $now0, '131042']);
$ins->execute([$wk, 'c', -3, 'whatsapp', 'HTTP 400 other', $now0, '132000']);
$ins->execute([$wk, 'd', -4, 'email', 'SMTP refused', $now0, '']);
$rows = array_column(array_map(static fn ($r) => $r + ['k' => $r['kind'] . '|' . $r['channel']], Engage::measures(30)['sends']), null, 'k');
ck('engage: measures give each row its commonest failure in words, and a plain error where there is no code',
   str_starts_with($rows[$wk . '|whatsapp']['why'] ?? '', '131042: Billing') && ($rows[$wk . '|email']['why'] ?? '') === 'SMTP refused');
$db->prepare('DELETE FROM engage_sends WHERE kind = ?')->execute([$wk]);

EngageChannels::$transport = null; Engage::$now = null; Engage::$only = null;
foreach (['AV_TERMII_API_KEY', 'AV_TERMII_SENDER_ID', 'AV_AT_USERNAME', 'AV_AT_API_KEY', 'AV_SMS_PROVIDER', 'AV_KAPSO_API_KEY', 'AV_KAPSO_PHONE_NUMBER_ID', 'AV_ENGAGE_PUBLISHERS'] as $k) putenv($k);
Engage::$affirmDefault = '1';
