<?php
/**
 * tests/occasions.test.php — special days beyond the birthday (lib/MemberOccasions.php,
 * BirthdayGifts' occasion wishes and showers, ADR 0126).
 *
 * Proven: every refusal on saving a day; a member changes and removes only their own; a
 * day nobody chose to share is never shown; a shared one reaches only the people near the
 * member, never the member themselves; a wish for it is checked by the AI and read only
 * by the member, one per person per day, apart from their birthday wish; gifts only for
 * the shower days, never to a minor, settled into the same wallet; the twelve steps'
 * Celebrations step ticks only once something is shared.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$op = Database::pdo();
MemberOccasions::ensure(); BirthdayGifts::ensure(); Birthdays::ensure(); MemberRoster::ensure();
$ob = 930000 + random_int(1, 9999) * 10;
[$A, $B, $C, $D] = [$ob + 1, $ob + 2, $ob + 3, $ob + 4];   // A celebrates, B same centre, C far, D a minor
$oday = Engage::hqToday();
$oyear = (int) substr($oday, 0, 4);
[$om, $od] = [(int) substr($oday, 5, 2), (int) substr($oday, 8, 2)];
$oClean = static function () use ($op, $A, $B, $C, $D): void {
    $in = implode(',', [$A, $B, $C, $D]);
    foreach (["DELETE FROM member_occasions WHERE user_id IN ($in)", "DELETE FROM birthday_wishes WHERE to_uid IN ($in) OR from_uid IN ($in)",
              "DELETE FROM birthday_gifts WHERE to_uid IN ($in) OR from_uid IN ($in)", "DELETE FROM member_profiles WHERE user_id IN ($in)",
              "DELETE FROM user_prefs WHERE user_id IN ($in)", "DELETE FROM user_notifications WHERE user_id IN ($in)", "DELETE FROM lms_users WHERE id IN ($in)"] as $q) {
        try { $op->exec($q); } catch (Throwable $e) {}
    }
};
$oClean();
foreach ([$A => 'Amaka Day', $B => 'Bisi Near', $C => 'Chuka Far', $D => 'Dayo Young'] as $id => $nm) {
    $op->prepare('INSERT INTO lms_users (id, name, email, password_hash, role, status) VALUES (?,?,?,?,?,?)')->execute([$id, $nm, 'oc' . $id . '@example.test', 'x', 'member', 'active']);
}
foreach ([$A => 'Occentre' . $ob, $B => 'Occentre' . $ob, $D => 'Occentre' . $ob, $C => 'Far' . $ob] as $id => $ctr) {
    $op->prepare('INSERT INTO member_profiles (user_id, centre) VALUES (?, ?)')->execute([$id, $ctr]);
}
Birthdays::set($D, ($oyear - 15) . '-06-01');
$whats = static fn(array $l): array => array_map(static fn($x) => $x['first'] . ':' . $x['what'], $l);

/* ── Saving a day ────────────────────────────────────────────────────── */
$base = ['kind' => 'wedding_anniversary', 'day' => $od, 'month' => $om, 'year' => 2019, 'title' => '', 'shared' => false];
ck('save: signed out is refused', !MemberOccasions::save(0, $base)['ok']);
ck('save: an unknown kind is refused', !MemberOccasions::save($A, ['kind' => 'zodiac'] + $base)['ok']);
ck('save: 31 February is refused', !MemberOccasions::save($A, ['day' => 31, 'month' => 2] + $base)['ok']);
ck('save: month 13 is refused', !MemberOccasions::save($A, ['month' => 13] + $base)['ok']);
ck('save: 29 February in a year without it is refused', !MemberOccasions::save($A, ['day' => 29, 'month' => 2, 'year' => 2023] + $base)['ok']);
ck('save: a year before 1900 is refused', !MemberOccasions::save($A, ['year' => 1850] + $base)['ok']);
ck('save: a year far ahead is refused', !MemberOccasions::save($A, ['year' => $oyear + 5] + $base)['ok']);
ck('save: a link in the name is refused', !MemberOccasions::save($A, ['title' => 'see www.x.com'] + $base)['ok']);
ck('save: a long name is refused', !MemberOccasions::save($A, ['title' => str_repeat('a', MemberOccasions::TITLE_MAX + 1)] + $base)['ok']);
$wed = MemberOccasions::save($A, $base);
ck('save: a wedding anniversary, kept private', $wed['ok'] && $wed['occasion']['shared'] === false && $wed['occasion']['shower'] === true);
$wid = (int) $wed['occasion']['id'];
ck('save: someone else cannot change it', !MemberOccasions::save($B, ['id' => $wid] + $base)['ok'] && MemberOccasions::get($wid)['user_id'] === $A);
ck('save: someone else cannot remove it', !MemberOccasions::remove($B, $wid)['ok'] && MemberOccasions::get($wid) !== null);
$cert = MemberOccasions::save($A, ['kind' => 'certification', 'title' => 'ICAN', 'year' => 0, 'shared' => true] + $base);
ck('save: a certification with its own name, no year, shared', $cert['ok'] && $cert['occasion']['title'] === 'ICAN' && $cert['occasion']['year'] === 0 && $cert['occasion']['shower'] === false);
$cid = (int) $cert['occasion']['id'];
for ($i = count(MemberOccasions::forMember($A)); $i < MemberOccasions::MAX; $i++) MemberOccasions::save($A, ['kind' => 'milestone', 'month' => 1, 'day' => 1] + $base);
ck('save: no more than the limit', !MemberOccasions::save($A, ['kind' => 'milestone', 'month' => 1, 'day' => 2] + $base)['ok']);
$op->prepare("DELETE FROM member_occasions WHERE user_id = ? AND kind = 'milestone'")->execute([$A]);
ck('save: what it is called', MemberOccasions::what(MemberOccasions::get($wid)) === 'wedding anniversary' && MemberOccasions::what(MemberOccasions::get($cid)) === 'professional certification (ICAN)');

/* ── Who is asked ────────────────────────────────────────────────────── */
$near = BirthdayGifts::celebrating($B);
ck('ask: a private day is never shown', !in_array('Amaka:wedding anniversary', $whats($near), true));
ck('ask: a shared day reaches someone near', in_array('Amaka:professional certification (ICAN)', $whats($near), true));
ck('ask: and not someone far', !in_array('Amaka:professional certification (ICAN)', $whats(BirthdayGifts::celebrating($C)), true));
ck('ask: and never the member themselves', BirthdayGifts::celebrating($A) === [] || !in_array($A, array_column(BirthdayGifts::celebrating($A), 'id'), true));
ck('ask: a wishes-only day offers no gift', (array_values(array_filter($near, fn($x) => $x['occasion'] === $cid))[0]['can_give'] ?? true) === false);
MemberOccasions::save($A, ['id' => $wid, 'shared' => true] + $base);
$near = BirthdayGifts::celebrating($B);
ck('ask: once shared, the anniversary shows, with gifts', (array_values(array_filter($near, fn($x) => $x['occasion'] === $wid))[0]['can_give'] ?? false) === true);
ck('mine: the member sees their shared days today', count(BirthdayGifts::mineOccasions($A)) === 2 && BirthdayGifts::mineOccasions($A)[0]['years'] === $oyear - 2019);
ck('mine: someone near does not see them as their own', BirthdayGifts::mineOccasions($B) === []);
$priv = MemberOccasions::save($A, ['kind' => 'milestone', 'title' => 'Quiet day', 'shared' => false] + $base);
ck('mine: a private day is not celebrated on their own Today either', !in_array(true, array_map(fn($x) => str_contains($x['what'], 'Quiet day'), BirthdayGifts::mineOccasions($A)), true));
MemberOccasions::remove($A, (int) $priv['occasion']['id']);

/* ── Wishes ──────────────────────────────────────────────────────────── */
BirthdayGifts::$moderator = static fn(string $b): array => ['ok' => true, 'kind' => true, 'reason' => 'Kind', 'via' => 'groq'];
ck('wish: someone far cannot', !BirthdayGifts::wish($C, $A, 'Well done', null, $cid)['ok']);
ck('wish: the member cannot wish themselves', !BirthdayGifts::wish($A, $A, 'Me', null, $cid)['ok']);
ck('wish: not for a day that is not today', !BirthdayGifts::wish($B, $A, 'Hi', null, $wid + 999999)['ok']);
$w1 = BirthdayGifts::wish($B, $A, 'Congratulations on ICAN!', null, $cid);
ck('wish: someone near sends one, checked and passed on', $w1['ok'] && $w1['status'] === 'released');
ck('wish: one each per day', !BirthdayGifts::wish($B, $A, 'Again', null, $cid)['ok']);
$w2 = BirthdayGifts::wish($B, $A, 'Happy anniversary!', null, $wid);
ck('wish: a second day takes its own wish', $w2['ok']);
ck('wish: the member reads each day’s own wishes', count(BirthdayGifts::wishesFor($A, $oyear, $cid)) === 1 && BirthdayGifts::wishesFor($A, $oyear, $cid)[0]['from'] === 'Bisi');
ck('wish: they are not counted as birthday wishes', BirthdayGifts::wishesFor($A, $oyear) === []);
$bell = $op->prepare("SELECT title FROM user_notifications WHERE user_id = ? AND title LIKE '%ICAN%'"); $bell->execute([$A]);
ck('wish: the bell names the day', (string) $bell->fetchColumn() === 'Bisi sent you a wish for your professional certification (ICAN)');
BirthdayGifts::$moderator = static fn(string $b): array => ['ok' => true, 'kind' => false, 'reason' => 'Mocking', 'via' => 'groq'];
MemberOccasions::save($A, ['kind' => 'graduation', 'shared' => true] + $base);
$grad = (int) array_values(array_filter(MemberOccasions::forMember($A), fn($o) => $o['kind'] === 'graduation'))[0]['id'];
ck('wish: an unkind one is declined and never shown', BirthdayGifts::wish($B, $A, 'lol finally', null, $grad)['status'] === 'declined' && BirthdayGifts::wishesFor($A, $oyear, $grad) === []);
BirthdayGifts::$moderator = null;

/* ── Gifts (showers) ─────────────────────────────────────────────────── */
ck('gift: none for a wishes-only day', !BirthdayGifts::prepare($B, $A, 500, '', null, $cid)['ok']);
ck('gift: none from someone far', !BirthdayGifts::prepare($C, $A, 500, '', null, $wid)['ok']);
ck('gift: below the smallest is refused', !BirthdayGifts::prepare($B, $A, 100, '', null, $wid)['ok']);
$g = BirthdayGifts::prepare($B, $A, 1000, 'For you both', null, $wid);
ck('gift: for the anniversary, opened', $g['ok'] && $g['what'] === 'wedding anniversary');
ck('gift: counted once confirmed, into the same wallet', BirthdayGifts::settle($g['reference'], true, 100000)['ok'] && BirthdayGifts::balance($A) === 100000);
$mine = array_values(array_filter(BirthdayGifts::mineOccasions($A), fn($x) => $x['occasion'] === $wid))[0] ?? [];
ck('gift: shown on the member’s day', ($mine['gifts'] ?? 0) === 1 && ($mine['gifts_kobo'] ?? 0) === 100000);
$bell = $op->prepare("SELECT title FROM user_notifications WHERE user_id = ? AND title LIKE '%gift%'"); $bell->execute([$A]);
ck('gift: the bell names the day', str_contains((string) $bell->fetchColumn(), 'gift for your wedding anniversary'));
$young = MemberOccasions::save($D, ['kind' => 'graduation', 'shared' => true] + $base);
ck('gift: never to a minor, even on a shower day', $young['ok'] && !BirthdayGifts::prepare($B, $D, 500, '', null, (int) $young['occasion']['id'])['ok']);
ck('gift: a birthday gift still needs a birthday', !BirthdayGifts::prepare($B, $A, 500)['ok']);

/* ── The twelve steps ────────────────────────────────────────────────── */
ck('steps: Celebrations ticks once a day is shared', MemberJourney::done($A)['celebrations'] ?? false);
$op->prepare('UPDATE member_occasions SET shared = 0 WHERE user_id = ?')->execute([$B]);
ck('steps: and not for someone who shared nothing', !(MemberJourney::done($B)['celebrations'] ?? true));
ck('remove: the member removes their own', MemberOccasions::remove($A, $cid)['ok'] && MemberOccasions::get($cid) === null);

$oClean();
