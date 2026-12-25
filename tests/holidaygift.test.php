<?php
/**
 * tests/holidaygift.test.php — every member claims a holiday gift on their portal (lib/HolidayGift.php, ADR 0124):
 *   · only signed-in members who did the first five journey steps, hold a role and completed a task,
 *     only the first GIFTS of them, only while claims are open, once each; an older claim is held;
 *   · collect at their centre or delivered, with a phone to call; changed only until packed;
 *   · staff move it (packed, received, cancelled with a reason); nobody moves their own;
 *   · sign-ins and profile completion during the window are tracked, with a CSV for packing;
 *   · the campaign AI is told about the gift, and a list keeps only those who have not claimed.
 * Run via tests/run.php (provides ck()). No network.
 */
declare(strict_types=1);

$sfx = bin2hex(random_bytes(3));
$db = Database::pdo();
HolidayGift::ensure(); MemberVisits::ensure(); MemberRoster::ensure();
$db->prepare('DELETE FROM holiday_gift_claims WHERE season = ?')->execute([HolidayGift::SEASON]);
putenv('AV_HOLIDAY_OPENS'); putenv('AV_HOLIDAY_CLOSES');
$at = static function (string $lagosDay): void { Engage::$now = (new DateTimeImmutable($lagosDay . ' 09:00:00', new DateTimeZone('UTC')))->getTimestamp(); };

$mk = static function (string $name, string $centre, bool $complete) use ($db, $sfx): int {
    $email = strtolower(strtok($name, ' ')) . '.hg' . $sfx . '@av.test';
    $db->prepare("INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, 'x', 'member', 'active')")->execute([$name, $email]);
    $id = (int) $db->lastInsertId();
    $db->prepare('INSERT INTO member_profiles (user_id, centre) VALUES (?, ?)')->execute([$id, $centre]);
    if ($complete) av_test_profile_done($id, $email);
    return $id;
};
$ada = $mk('Ada Okafor', 'Alimosho', true);
$bola = $mk('Bola Ade', '', true);           // no centre: delivery only
$chi = $mk('Chi Eze', 'Ikeja', false);       // profile not finished
$staff = $mk('Tolu Staff', 'Ikeja', true);   // a member who also works in the office
/* The journey steps each member has done (MemberJourney::done is tested in its own file): all, unless listed here. */
$unready = [$chi => HolidayGift::NEEDS];
HolidayGift::$stepsFor = static function (int $uid) use (&$unready): array {
    $all = array_fill_keys(array_keys(MemberJourney::STEPS), true);
    foreach ($unready[$uid] ?? [] as $k) $all[$k] = false;
    return $all;
};
$dele = $mk('Dele Partial', 'Ikeja', true);
$unready[$dele] = ['accountability', 'productivity'];   // has not joined a circle nor finished a task
$emailOf = static fn(int $id): string => (string) $db->query('SELECT email FROM lms_users WHERE id = ' . $id)->fetchColumn();
$pickup = ['how' => 'pickup'];
$deliver = ['how' => 'delivery', 'address' => '12 Adeola Street, by the market', 'city' => 'Ikeja', 'state' => 'Lagos'];

/* ── The window ── */
$at('2026-12-24');
$r = HolidayGift::claim($ada, $pickup);
ck('gift: refused before claims open, saying when they open', !$r['ok'] && $r['code'] === 'closed' && str_contains($r['error'], '25 December'));
$at('2027-01-07');
ck('gift: refused after they close', HolidayGift::claim($ada, $pickup)['code'] === 'closed');
putenv('AV_HOLIDAY_CLOSES=2027-01-10');
ck('gift: the office can move the window', HolidayGift::isOpen('2027-01-07') && !HolidayGift::isOpen('2027-01-11'));
putenv('AV_HOLIDAY_CLOSES');
$at('2026-12-25');
ck('gift: open on Christmas Day, Lagos time', HolidayGift::isOpen());

/* ── Who may claim ── */
ck('gift: nobody signed in', HolidayGift::claim(0, $pickup)['code'] === 'signin');
$r = HolidayGift::claim($chi, $pickup);
ck('gift: a member who has not done the steps is told them, and nothing is saved', !$r['ok'] && $r['code'] === 'steps' && count($r['missing']) === count(HolidayGift::NEEDS) && HolidayGift::mine($chi) === null);
$r = HolidayGift::claim($dele, $pickup);
ck('gift: …only the steps still to do: a seat in a Circle of Influence and a task', $r['code'] === 'steps' && $r['missing'] === ['accountability', 'productivity']
    && str_contains($r['error'], 'circle of influence') && str_contains($r['error'], 'task') && HolidayGift::mine($dele) === null);
ck('gift: the steps are the first five, a role and a task', array_slice(HolidayGift::NEEDS, 0, 5) === array_slice(array_keys(MemberJourney::STEPS), 0, 5)
    && in_array('responsibility', HolidayGift::NEEDS, true) && in_array('productivity', HolidayGift::NEEDS, true));
ck('gift: how must be chosen', HolidayGift::claim($ada, ['how' => 'teleport'])['code'] === 'invalid');
ck('gift: collecting needs a centre on the profile', str_contains((string) HolidayGift::claim($bola, $pickup)['error'], 'no centre'));
ck('gift: delivery needs a real address, city and state', HolidayGift::claim($bola, ['address' => 'here'] + $deliver)['code'] === 'invalid'
    && HolidayGift::claim($bola, ['city' => ''] + $deliver)['code'] === 'invalid');
ck('gift: no links in the address', HolidayGift::claim($bola, ['address' => 'see https://maps.example/xyz please'] + $deliver)['code'] === 'invalid');
ck('gift: a phone that is not a phone is refused', HolidayGift::claim($bola, ['phone' => '123'] + $deliver)['code'] === 'invalid');
ck('gift: none of those saved anything', HolidayGift::mine($bola) === null && HolidayGift::mine($ada) === null);

/* ── Claiming ── */
$r = HolidayGift::claim($ada, $pickup);
$c = $r['claim'] ?? [];
ck('gift: a complete member claims, to collect at their centre', $r['ok'] && $c['how'] === 'pickup' && $c['centre'] === 'Alimosho' && $c['status'] === 'claimed');
ck('gift: …the phone on their profile is used when none is given', MemberSetup::phoneOk($c['phone']) && $c['phone'] === MemberSetup::state($ada)['phone']);
$r = HolidayGift::claim($bola, $deliver);
ck('gift: another claims delivery', $r['ok'] && $r['claim']['how'] === 'delivery' && $r['claim']['city'] === 'Ikeja');
ck('gift: one claim each: claiming again changes it, never a second gift', HolidayGift::claim($ada, $deliver)['ok'] && HolidayGift::mine($ada)['how'] === 'delivery'
    && (int) $db->query('SELECT COUNT(*) FROM holiday_gift_claims WHERE user_id = ' . $ada)->fetchColumn() === 1);
HolidayGift::claim($ada, $pickup);
$aud = (string) $db->query("SELECT detail FROM lms_audit WHERE action = 'holiday_gift.claim' AND target = 'user:$bola'")->fetchColumn();
ck('gift: the claim is audited, without the address', $aud !== '' && !str_contains($aud, 'Adeola') && str_contains($aud, 'delivery'));

/* ── Staff ── */
$aid = (int) HolidayGift::mine($ada)['id']; $bid = (int) HolidayGift::mine($bola)['id'];
$sid = (int) HolidayGift::claim($staff, $pickup)['claim']['id'];
ck('gift staff: nobody moves their own gift', HolidayGift::move($sid, 'ready', $emailOf($staff))['code'] === 'own' && HolidayGift::mine($staff)['status'] === 'claimed');
ck('gift staff: an unknown step is refused', HolidayGift::move($aid, 'shipped', 'office@av.test')['code'] === 'state');
ck('gift staff: cancelling needs a reason the member sees', HolidayGift::move($aid, 'cancelled', 'office@av.test', '')['code'] === 'invalid');
ck('gift staff: packed', HolidayGift::move($aid, 'ready', $emailOf($staff))['ok'] && HolidayGift::mine($ada)['status'] === 'ready' && HolidayGift::mine($ada)['ready_by'] === $emailOf($staff));
ck('gift: once packed, the member cannot change it', HolidayGift::claim($ada, $deliver)['code'] === 'locked' && HolidayGift::mine($ada)['how'] === 'pickup');
ck('gift staff: received', HolidayGift::move($aid, 'handed', 'office@av.test')['ok'] && HolidayGift::mine($ada)['status'] === 'handed');
ck('gift staff: …and not twice, nor back', HolidayGift::move($aid, 'handed', 'office@av.test')['code'] === 'state' && HolidayGift::move($aid, 'ready', 'office@av.test')['code'] === 'state');
ck('gift staff: steps are audited', (int) $db->query("SELECT COUNT(*) FROM lms_audit WHERE action IN ('holiday_gift.ready','holiday_gift.handed') AND target = 'user:$ada'")->fetchColumn() === 2);

/* ── Only the first five ── */
ck('five: three claimed so far, two left', HolidayGift::left() === HolidayGift::GIFTS - 3);
$e1 = $mk('Efe One', 'Ikeja', true); $e2 = $mk('Femi Two', 'Ikeja', true); $e3 = $mk('Gbenga Three', 'Ikeja', true);
ck('five: the fourth and fifth claim', HolidayGift::claim($e1, $pickup)['ok'] && HolidayGift::claim($e2, $pickup)['ok'] && HolidayGift::left() === 0);
$r = HolidayGift::claim($e3, $pickup);
ck('five: the sixth is told they are all claimed, and nothing is saved', !$r['ok'] && $r['code'] === 'gone' && HolidayGift::mine($e3) === null);
ck('five: someone already claimed may still change how they get theirs', HolidayGift::claim($e2, $deliver)['ok'] && HolidayGift::mine($e2)['how'] === 'delivery');
$e1c = (int) HolidayGift::mine($e1)['id'];
HolidayGift::move($e1c, 'cancelled', 'office@av.test', 'Declined it');
ck('five: a cancelled claim frees its gift for the next member', HolidayGift::left() === 1 && HolidayGift::claim($e3, $pickup)['ok'] && HolidayGift::left() === 0);
/* A claim made before the steps were asked: kept, but held until the member has done them. */
$old = $mk('Ola Early', 'Ikeja', true);
$db->prepare("INSERT INTO holiday_gift_claims (season, user_id, how, centre, phone, status, claimed_at) VALUES (?, ?, 'pickup', 'Ikeja', '08051234567', 'claimed', '2026-12-25 08:00:00')")->execute([HolidayGift::SEASON, $old]);
$unready[$old] = ['wallet'];
$oid = (int) HolidayGift::mine($old)['id'];
ck('held: an earlier claim is not packed while steps remain', HolidayGift::move($oid, 'ready', 'office@av.test')['code'] === 'waiting' && HolidayGift::mine($old)['status'] === 'claimed');
ck('held: …nor marked received', HolidayGift::move($oid, 'handed', 'office@av.test')['code'] === 'waiting');
unset($unready[$old]);
ck('held: once the steps are done, it is packed', HolidayGift::move($oid, 'ready', 'office@av.test')['ok']);

/* ── The tracking ── */
$db->prepare("INSERT INTO member_visits (user_id, day, hits) VALUES (?, '2026-12-20', 1), (?, '2026-12-26', 3), (?, '2026-12-27', 1)")->execute([$chi, $ada, $ada]);
$rep = HolidayGift::report();
$row = static function (int $id) use ($rep): array { foreach ($rep['rows'] as $x) if ($x['user_id'] === $id) return $x; return []; };
ck('report: a sign-in during the window is the first day seen', $row($ada)['signed_in'] === '2026-12-26');
ck('report: a sign-in before it does not count', $row($chi)['signed_in'] === '');
ck('report: an unfinished profile is shown as such', $row($chi)['profile_complete'] === false && $row($ada)['profile_complete'] === true && $row($ada)['profile_done_at'] !== '');
ck('report: who has done the steps', $row($ada)['qualified'] === true && $row($chi)['qualified'] === false && $rep['totals']['gifts'] === HolidayGift::GIFTS && $rep['totals']['left'] === HolidayGift::left());
ck('report: where each gift is', $row($ada)['status'] === 'handed' && $row($bola)['status'] === 'claimed' && $row($chi)['status'] === '');
$alim = array_values(array_filter($rep['centres'], static fn($c) => $c['centre'] === 'Alimosho'))[0] ?? [];
ck('report: by centre', ($alim['claimed'] ?? 0) >= 1 && ($alim['handed'] ?? 0) >= 1);
ck('report: totals add up', $rep['totals']['claimed'] >= 3 && $rep['totals']['handed'] >= 1 && $rep['totals']['delivery'] >= 1 && $rep['totals']['members'] >= 4);
$csv = HolidayGift::csv();
ck('report CSV: every member, with the delivery address for the packers', str_contains($csv, 'Chi Eze') && str_contains($csv, 'Not claimed') && str_contains($csv, '12 Adeola Street'));
$evil = $mk('Eve Formula', 'Ikeja', true);
$db->prepare('UPDATE lms_users SET name = ? WHERE id = ?')->execute(['=HYPERLINK("x") Eve', $evil]);   // after the profile, which names the account First Last
ck('report CSV: a name cannot run as a spreadsheet formula', str_contains(HolidayGift::csv(), "'=HYPERLINK") );

/* ── Engage ── */
$lid = (int) EngageLists::save(0, ['name' => 'Gift not claimed ' . $sfx, 'rules' => ['who' => 'gift_unclaimed']], 'office@av.test')['list']['id'];
Engage::$only = [$ada, $bola, $chi, $staff];
$ids = array_map(static fn($m) => (int) $m['id'], EngageLists::members($lid));
ck('list: "has not claimed" keeps only those who have not', in_array($chi, $ids, true) && !in_array($ada, $ids, true) && !in_array($bola, $ids, true));
Engage::$only = null;
$b = EngageCampaigns::brief('', 0, ['2026-12-25', '2027-01-01']);
ck('campaign: the AI is told about the gift while claims are open', str_contains(implode(' ', $b['ahead']), 'claim a holiday gift'));
ck('campaign: …and not for days outside the window', HolidayGift::fact('2027-02-01', '2027-02-20') === null);

/* ── The portal pages ── */
$api = (string) file_get_contents(AV_ROOT . '/portal/holiday.php');
ck('portal: the claim is the session\'s member, CSRF-checked and rate-limited', str_contains($api, "av_require_write(\$uid, 'holiday'") && str_contains($api, 'HolidayGift::claim($uid, $in)') && !preg_match('/\$in\[.user_id|\$in\[.uid/', $api));
$card = (string) file_get_contents(AV_ROOT . '/portal/holiday-card.php');
ck('portal: the card is only for a member who claimed', str_contains($card, "!\$c || \$c['status'] === 'cancelled'"));
$adm = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('admin: the gift actions are management-only (addresses and phones)', (bool) preg_match("~managementOnly = \[.*'holiday_report', 'holiday_export', 'holiday_move',.*?\];~s", $adm));
if (function_exists('imagettftext')) {
    $png = BirthdayGifts::cardPng('Ada', 2026, null, HolidayGift::CARD_LINE, HolidayGift::HEADLINE);
    ck('card: the season\'s card draws', is_string($png) && str_starts_with($png, "\x89PNG"));
}

Engage::$now = null; HolidayGift::$stepsFor = null;
$db->prepare('DELETE FROM holiday_gift_claims WHERE season = ?')->execute([HolidayGift::SEASON]);
$db->exec('DELETE FROM engage_lists');
