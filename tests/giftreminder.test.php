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
HolidayGift::$stepsFor = null;
Engage::$now = null;
