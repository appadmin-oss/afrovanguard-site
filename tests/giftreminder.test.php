<?php
/**
 * tests/giftreminder.test.php — holiday gift reminders and titles (ADR 0137):
 *   · a greeting uses the first name, skipping a title typed into the name ("Miss Ada" → "Ada");
 *   · a member may choose a title (no "Miss"); only greetName() puts it before the name;
 *   · the gift reminder goes on GIFT_DAYS from GIFT_AT, only to members who have not claimed,
 *     only while claims are open and gifts are left; it names their steps, never anyone else;
 *     the day before claims close it is the last call.
 * Run via tests/run.php (provides ck()). No network.
 */
declare(strict_types=1);

$sfx = bin2hex(random_bytes(3));
$db = Database::pdo();
HolidayGift::ensure(); MemberSetup::ensure(); MemberRoster::ensure();
$db->prepare('DELETE FROM holiday_gift_claims WHERE season = ?')->execute([HolidayGift::SEASON]);
putenv('AV_HOLIDAY_OPENS'); putenv('AV_HOLIDAY_CLOSES');
$at = static function (string $lagosDay): void { Engage::$now = (new DateTimeImmutable($lagosDay . ' 09:00:00', new DateTimeZone('UTC')))->getTimestamp(); };
$mk = static function (string $name) use ($db, $sfx): int {
    $email = strtolower(preg_replace('/\W/', '', $name)) . '.gr' . $sfx . '@av.test';
    $db->prepare("INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, 'x', 'member', 'active')")->execute([$name, $email]);
    $id = (int) $db->lastInsertId();
    $db->prepare('INSERT INTO member_profiles (user_id, centre) VALUES (?, ?)')->execute([$id, 'Ikeja']);
    return $id;
};

/* ── Names and titles ── */
ck('names: a title typed into the name is skipped', Engage::firstName('Miss Ada Obi') === 'Ada' && Engage::firstName('Dr. Tunde Bakare') === 'Tunde'
   && Engage::firstName('Engr Bola') === 'Bola' && Engage::firstName('Mrs') === 'friend' && Engage::firstName('Ada') === 'Ada');
$ngozi = $mk('Ngozi Eze');
ck('titles: none until chosen', MemberSetup::titleOf($ngozi) === '' && Engage::greetName($ngozi, 'Ngozi') === 'Ngozi');
$r = MemberSetup::setTitle($ngozi, 'Miss');
ck('titles: "Miss" is not offered', !$r['ok'] && !isset(MemberSetup::TITLES['Miss']) && MemberSetup::titleOf($ngozi) === '');
ck('titles: junk is refused', !MemberSetup::setTitle($ngozi, 'Queen<script>')['ok']);
ck('titles: nobody can set one without an account', !MemberSetup::setTitle(0, 'Ms')['ok']);
ck('titles: a chosen title is put before the first name', MemberSetup::setTitle($ngozi, 'Ms')['ok'] && MemberSetup::titleOf($ngozi) === 'Ms.'
   && Engage::greetName($ngozi, 'Ngozi') === 'Ms. Ngozi' && Engage::greetName($ngozi, 'friend') === 'friend');
ck('titles: setting one is audited', (bool) $db->query("SELECT 1 FROM lms_audit WHERE action = 'profile_title' AND target = 'user:$ngozi'")->fetchColumn());
ck('titles: clearing it works', MemberSetup::setTitle($ngozi, '')['ok'] && MemberSetup::titleOf($ngozi) === '');
ck('titles: the joining form refuses a title not on the list', MemberSetup::checkEssentials(['title' => 'Miss'] + av_test_essentials()) !== null
   && MemberSetup::checkEssentials(['title' => 'Dr'] + av_test_essentials()) === null && MemberSetup::checkEssentials(av_test_essentials()) === null);

/* ── Who gets the reminder ── */
$amaka = $mk('Miss Amaka Obi');
$dayo = $mk('Dayo Claimed');
MemberSetup::setTitle($amaka, 'Ms');
$todo = [$amaka => ['accountability', 'productivity']];
HolidayGift::$stepsFor = static function (int $uid) use (&$todo): array {
    $all = array_fill_keys(array_keys(MemberJourney::STEPS), true);
    foreach ($todo[$uid] ?? [] as $k) $all[$k] = false;
    return $all;
};
$at('2026-12-28');
ck('due: on a reminder day from 10:00, to a member who has not claimed', Engage::giftDue($amaka, '2026-12-28', '10:00'));
ck('due: not before 10:00', !Engage::giftDue($amaka, '2026-12-28', '09:59'));
ck('due: not on other days', !Engage::giftDue($amaka, '2026-12-29', '12:00') && !Engage::giftDue($amaka, '2026-12-27', '12:00'));
ck('due: not after claims close', !Engage::giftDue($amaka, '2027-01-07', '12:00'));
$db->prepare("INSERT INTO holiday_gift_claims (season, user_id, how, status, claimed_at) VALUES (?, ?, 'pickup', 'claimed', ?)")->execute([HolidayGift::SEASON, $dayo, '2026-12-27 10:00:00']);
ck('due: not to a member who has claimed', !Engage::giftDue($dayo, '2026-12-28', '10:00'));
$db->prepare("UPDATE holiday_gift_claims SET status = 'cancelled' WHERE user_id = ?")->execute([$dayo]);
ck('due: again once their claim was cancelled', Engage::giftDue($dayo, '2026-12-28', '10:00'));

/* ── What it says ── */
$m = Engage::giftMessage($amaka, '2026-12-28');
ck('message: greets by their title and name, not the title typed into the name', str_contains($m['text'], 'Season’s greetings, Ms. Amaka.') && !str_contains($m['text'], 'Miss'));
ck('message: says the gift is waiting, how many are left, and their steps', str_contains($m['text'], 'has not been claimed') && str_contains($m['text'], 'of our ' . HolidayGift::GIFTS . ' gifts')
   && str_contains($m['text'], 'You have done 5 of 7') && str_contains($m['text'], 'Claims close on 6 January.'));
ck('message: names nobody else', !str_contains($m['text'], 'Dayo') && !str_contains($m['text'], 'Ngozi'));
ck('message: no religious words', !preg_match('/\b(god|bless|church|mosque|pray|amen)\b/i', $m['text'] . $m['title']));
$last = Engage::giftMessage($amaka, '2027-01-05');
ck('message: the day before claims close is the last call', str_contains($last['title'], 'Last call') && str_contains($last['text'], 'last call'));
$todo[$amaka] = [];
ck('message: once every step is done, it says to claim now', str_contains(Engage::giftMessage($amaka, '2026-12-31')['text'], 'claim yours now'));

/* ── No gifts left: no reminders ── */
for ($i = 0; $i < HolidayGift::GIFTS; $i++) {
    $x = $mk("Filler $i");
    $db->prepare("INSERT INTO holiday_gift_claims (season, user_id, how, status, claimed_at) VALUES (?, ?, 'pickup', 'claimed', ?)")->execute([HolidayGift::SEASON, $x, '2026-12-27 10:00:00']);
}
ck('due: not once every gift is taken', HolidayGift::left() === 0 && !Engage::giftDue($amaka, '2026-12-31', '10:00'));

$db->prepare('DELETE FROM holiday_gift_claims WHERE season = ?')->execute([HolidayGift::SEASON]);

/* ── The run never stops at one member (the "it stops" report, 28 December) ── */
$r1 = $mk('Run First'); $r2 = $mk('Run Broken'); $r3 = $mk('Run Third');
Engage::$only = [$r1, $r2, $r3];
Engage::$now = (new DateTimeImmutable('2026-12-28 10:30:00', new DateTimeZone('Africa/Lagos')))->getTimestamp();
HolidayGift::$stepsFor = static function (int $uid) use ($r2): array {
    if ($uid === $r2) throw new RuntimeException('odd data for one member');
    return [];
};
$t = Engage::cronTick();
$got = static fn(int $uid): int => (int) $db->query("SELECT COUNT(*) FROM engage_sends WHERE kind = 'gift' AND ref = '2026-12-28' AND user_id = $uid AND ok = 1")->fetchColumn();
ck('run: a member whose data fails is skipped and logged as an error', $t['errors'] >= 1 && $got($r2) === 0);
ck('run: the members after them are still reminded', $got($r1) >= 1 && $got($r3) >= 1);
$ch = static fn(int $uid): array => $db->query("SELECT channel FROM engage_sends WHERE kind = 'gift' AND ref = '2026-12-28' AND user_id = $uid")->fetchAll(PDO::FETCH_COLUMN);
ck('run: the reminder goes by email as well as WhatsApp, since WhatsApp delivery is not confirmed',
   !EngageChannels::available('email') || in_array('email', $ch($r1), true));

/* A member with a WhatsApp number: WhatsApp AND email, since WhatsApp delivery is never confirmed. */
$r5 = $mk('Run Phone');
$db->prepare('UPDATE member_profiles SET phone = ? WHERE user_id = ?')->execute(['+2348031234567', $r5]);
EngageChannels::$transport = static fn(string $m, string $url, array $h, string $body): array => str_contains($url, 'kapso')
    ? ['status' => 200, 'body' => '{"messages":[{"id":"wamid.gift"}]}', 'error' => ''] : ['status' => 500, 'body' => '', 'error' => 'unexpected'];
putenv('AV_KAPSO_API_KEY=kk'); putenv('AV_KAPSO_PHONE_NUMBER_ID=123');
Engage::$only = [$r5];
Engage::cronTick();
$c5 = $ch($r5);
ck('run: a member with WhatsApp gets the reminder there and by email too', in_array('whatsapp', $c5, true) && in_array('email', $c5, true));
putenv('AV_KAPSO_API_KEY'); putenv('AV_KAPSO_PHONE_NUMBER_ID'); EngageChannels::$transport = null;

/* Out of time: no member is started, and the run says why. */
HolidayGift::$stepsFor = static fn(int $uid): array => [];
$r4 = $mk('Run Late');
Engage::$only = [$r4];
$saved = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
$_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 100000;
$_SERVER['AV_TICK_FROM_REQUEST'] = 1;   // behave as a web request, whose clock starts with the request
$t = Engage::cronTick();
unset($_SERVER['AV_TICK_FROM_REQUEST']);
ck('run: past its time it stops before starting a member, and says the next run carries on', str_starts_with((string) ($t['stopped'] ?? ''), 'time') && $got($r4) === 0);
if ($saved === null) unset($_SERVER['REQUEST_TIME_FLOAT']); else $_SERVER['REQUEST_TIME_FLOAT'] = $saved;
$t = Engage::cronTick();
ck('run: the next run carries on', $got($r4) >= 1);
$_SERVER['AV_TICK_FROM_REQUEST'] = 1;
ck('run: on the web the deadline keeps a margin inside the host limit', Engage::deadline() <= (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true)) + max(10, ((int) ini_get('max_execution_time') ?: 120) - Engage::TICK_MARGIN) + 0.001);
unset($_SERVER['AV_TICK_FROM_REQUEST']);
ck('run: from the command line a long-lived process still gets a fresh window', Engage::deadline() >= microtime(true) + 10);

/* A send the host killed half-way is tried again once, not never. */
$ins = $db->prepare("INSERT INTO engage_sends (kind, ref, user_id, channel, ok, attempts, sent_at) VALUES ('gift', ?, ?, 'whatsapp', 0, 1, ?)");
$ago = static fn(int $s): string => gmdate('Y-m-d H:i:s', Engage::nowTs() - $s);
$ins->execute(['orph-old-' . $sfx, $r1, $ago(1200)]);
$ins->execute(['orph-new-' . $sfx, $r1, $ago(300)]);
$ins->execute(['orph-stale-' . $sfx, $r1, $ago(3 * 86400)]);
Engage::retryOrphans();
$row = static fn(string $ref): array => $db->query("SELECT code, retry_at FROM engage_sends WHERE ref = " . $db->quote($ref))->fetch(PDO::FETCH_ASSOC);
ck('orphans: a send cut off 20 minutes ago is set to be tried again', $row('orph-old-' . $sfx)['code'] === 'orphan' && $row('orph-old-' . $sfx)['retry_at'] !== '');
ck('orphans: one cut off 5 minutes ago may still be in flight: left alone', $row('orph-new-' . $sfx)['code'] === '');
ck('orphans: one from days ago is left alone', $row('orph-stale-' . $sfx)['code'] === '');

Engage::$only = null;
HolidayGift::$stepsFor = null;
Engage::$now = null;
