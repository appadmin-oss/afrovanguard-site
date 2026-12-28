<?php
/**
 * tests/birthdaygifts.test.php — birthday wishes, gifts into the wallet, and payouts (lib/BirthdayGifts.php, ADR 0093).
 *
 * Proven: only people near a member who shares their birthday are asked; wishes are one
 * each and only the birthday member reads them; a gift is ₦200 to the cap, never to a
 * minor, and counts once, only when the provider confirms at least the amount; the webhook
 * sends it here, never to donations; a withdrawal cannot exceed the balance, one at a time;
 * two staff people pay it out and nobody decides their own; every staff step is audited;
 * the card carries no sign.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$gp = Database::pdo();
BirthdayGifts::ensure(); Birthdays::ensure(); MemberRoster::ensure();
$gb = 890000 + random_int(1, 9999) * 10;
[$A, $B, $C, $D, $E] = [$gb + 1, $gb + 2, $gb + 3, $gb + 4, $gb + 5];   // A birthday, B same centre, C far, D a minor, E staff
$gday = Engage::hqToday();
$gyear = (int) substr($gday, 0, 4);
$gClean = static function () use ($gp, $A, $B, $C, $D, $E): void {
    $ids = [$A, $B, $C, $D, $E];
    $in = implode(',', $ids);
    foreach (["DELETE FROM birthday_wishes WHERE to_uid IN ($in) OR from_uid IN ($in)", "DELETE FROM birthday_gifts WHERE to_uid IN ($in) OR from_uid IN ($in)",
              "DELETE FROM gift_withdrawals WHERE user_id IN ($in)", "DELETE FROM member_profiles WHERE user_id IN ($in)",
              "DELETE FROM user_prefs WHERE user_id IN ($in)", "DELETE FROM user_notifications WHERE user_id IN ($in)", "DELETE FROM lms_users WHERE id IN ($in)"] as $q) {
        try { $gp->exec($q); } catch (Throwable $e) {}
    }
};
$gClean();
foreach ([$A => 'Adaeze Gift', $B => 'Bola Near', $C => 'Chidi Far', $D => 'Dami Young', $E => 'Efe Staff'] as $id => $nm) {
    $gp->prepare('INSERT INTO lms_users (id, name, email, password_hash, role, status) VALUES (?,?,?,?,?,?)')->execute([$id, $nm, 'bg' . $id . '@example.test', 'x', 'member', 'active']);
}
foreach ([$A => 'Testcentre' . $gb, $B => 'Testcentre' . $gb, $D => 'Testcentre' . $gb, $E => 'Testcentre' . $gb, $C => 'Elsewhere' . $gb] as $id => $ctr) {
    $gp->prepare('INSERT INTO member_profiles (user_id, centre) VALUES (?, ?)')->execute([$id, $ctr]);
}
Birthdays::set($A, substr($gday, 5));
Birthdays::set($D, ($gyear - 15) . '-' . substr($gday, 5));
$names = static fn(array $l): array => array_column($l, 'first');

/* ── Who is asked ────────────────────────────────────────────────────── */
ck('ask: nobody is asked while the member has not shared their birthday', BirthdayGifts::celebrating($B) === []);
Prefs::set($A, Milestones::PREF_BIRTHDAY, '1');
Prefs::set($D, Milestones::PREF_BIRTHDAY, '1');
$seen = BirthdayGifts::celebrating($B);
ck('ask: someone at the same centre is asked, closest first', $names($seen) === ['Adaeze', 'Dami'] || $names($seen) === ['Dami', 'Adaeze']);
ck('ask: someone far away is not', BirthdayGifts::celebrating($C) === []);
ck('ask: never yourself', !in_array('Adaeze', $names(BirthdayGifts::celebrating($A)), true));
ck('ask: a minor can be wished, never given money', (($x = array_values(array_filter($seen, fn($s) => $s['id'] === $D)))[0]['can_give'] ?? true) === false
   && (array_values(array_filter($seen, fn($s) => $s['id'] === $A))[0]['can_give'] ?? false) === true);
ck('ask: an adult with no birth year can receive', BirthdayGifts::canReceiveMoney($A));

/* ── Wishes ──────────────────────────────────────────────────────────── */
ck('wish: empty is refused', !BirthdayGifts::wish($B, $A, '   ')['ok']);
ck('wish: too long is refused', !BirthdayGifts::wish($B, $A, str_repeat('x', BirthdayGifts::WISH_MAX + 1))['ok']);
ck('wish: someone far away cannot', !BirthdayGifts::wish($C, $A, 'Happy day')['ok']);
ck('wish: nobody wishes themselves', !BirthdayGifts::wish($A, $A, 'Me')['ok']);
/* The AI checks every wish (ADR 0109). While it cannot answer, the wish waits. */
$asked = [];
$aiDown = static function (string $b) use (&$asked): array { $asked[] = $b; return ['ok' => false, 'error' => 'Rate limit reached']; };
BirthdayGifts::$moderator = $aiDown;
$sent = BirthdayGifts::wish($B, $A, 'Happy birthday, Ada.');
ck('wish: someone near can; with the AI unable to answer, it waits', $sent['ok'] && ($sent['held'] ?? false) && $sent['status'] === 'held' && $asked === ['Happy birthday, Ada.']);
ck('wish: once a year', !BirthdayGifts::wish($B, $A, 'Again')['ok']);
Notifications::ensure();
$bells = static fn() => (int) $gp->query("SELECT COUNT(*) FROM user_notifications WHERE user_id = $A")->fetchColumn();
ck('held: the birthday member does not see it yet, and gets no bell', BirthdayGifts::wishesFor($A) === [] && $bells() === 0);
$q = array_values(array_filter(BirthdayGifts::wishQueue('held'), static fn($w) => $w['to_email'] === "bg$A@example.test"));
ck('held: it waits in the office\'s queue, with who sent it and to whom', count($q) === 1 && $q[0]['body'] === 'Happy birthday, Ada.' && $q[0]['from'] === 'Bola Near');
$wid = $q[0]['id'];
ck('held: the sender cannot pass on their own wish', ($r = BirthdayGifts::decideWish($wid, true, "bg$B@example.test")) && !$r['ok'] && $r['code'] === 'own');
ck('held: the birthday member cannot pass it on to themselves', !BirthdayGifts::decideWish($wid, true, "BG$A@example.test")['ok']);
ck('held: no Studio account, no decision', !BirthdayGifts::decideWish($wid, true, '')['ok'] && BirthdayGifts::wishesFor($A) === []);
ck('held: somebody else passes it on', BirthdayGifts::decideWish($wid, true, "office.$gb@afrovanguard.org.ng")['ok']);
$w = BirthdayGifts::wishesFor($A);
ck('wish: the birthday member reads it, with the sender\'s first name only', count($w) === 1 && $w[0]['from'] === 'Bola' && $w[0]['body'] === 'Happy birthday, Ada.');
ck('wish: nobody else reads it', BirthdayGifts::wishesFor($B) === []);
ck('wish: the birthday member gets a bell once it is passed on', $bells() >= 1);
ck('held: a wish is decided once', !BirthdayGifts::decideWish($wid, false, "office.$gb@afrovanguard.org.ng")['ok']);
$au = $gp->prepare("SELECT COUNT(*) FROM lms_audit WHERE action = 'birthday_wish_released' AND target = ?");
$au->execute(['birthday_wish:' . $wid]);
ck('held: passing it on is audited', (int) $au->fetchColumn() === 1);
/* The AI says no: declined at once, never shown, no bell, its reason kept. */
BirthdayGifts::$moderator = static fn(string $b): array => ['ok' => true, 'kind' => false, 'reason' => 'Mocks the member', 'via' => 'groq'];
$no = BirthdayGifts::wish($E, $A, 'Unkind words.');
$dec = array_values(array_filter(BirthdayGifts::wishQueue('declined'), static fn($x) => $x['from_email'] === "bg$E@example.test"));
ck('ai: an unkind wish is declined at once, and the sender is told', $no['ok'] && $no['status'] === 'declined' && count(BirthdayGifts::wishesFor($A)) === 1);
ck('ai: …with the AI\'s reason and who decided', $dec && $dec[0]['reason'] === 'Mocks the member' && $dec[0]['reviewed_by'] === 'ai:groq');
ck('ai: …and it rings no bell', (int) $gp->query("SELECT COUNT(*) FROM user_notifications WHERE user_id = $A AND dedupe_key LIKE '%:$E'")->fetchColumn() === 0);
/* The AI says yes: passed on at once, with a bell; no person involved. */
BirthdayGifts::$moderator = static fn(string $b): array => ['ok' => true, 'kind' => true, 'reason' => 'Warm wish', 'via' => 'groq'];
$yes = BirthdayGifts::wish($E, $D, 'Happy birthday Dami, enjoy your day!');
ck('ai: a kind wish goes straight through', $yes['ok'] && $yes['status'] === 'released' && count(BirthdayGifts::wishesFor($D)) === 1
    && (int) $gp->query("SELECT COUNT(*) FROM user_notifications WHERE user_id = $D")->fetchColumn() === 1);
/* A link or a phone number is declined without asking the AI. */
$asked = []; BirthdayGifts::$moderator = static function (string $b) use (&$asked): array { $asked[] = $b; return ['ok' => true, 'kind' => true]; };
ck('rules: a link is declined, and the AI is not asked', BirthdayGifts::wish($B, $D, 'HBD! see www.promo.ng for gifts')['status'] === 'declined' && $asked === []);
ck('rules: a phone number is declined', BirthdayGifts::wish($A, $D, 'Call me on 0803 123 4567')['status'] === 'declined' && count(BirthdayGifts::wishesFor($D)) === 1);
/* While the AI is down a wish waits; the cron asks again and passes it on. */
BirthdayGifts::$moderator = $aiDown;
ck('cron: a wish sent while the AI is down waits', BirthdayGifts::wish($D, $A, 'Happy birthday from Dami.')['status'] === 'held' && count(BirthdayGifts::wishesFor($A)) === 1);
ck('cron: still down, still waiting', BirthdayGifts::moderateHeld() >= 0 && count(BirthdayGifts::wishesFor($A)) === 1);
BirthdayGifts::$moderator = static fn(string $b): array => ['ok' => true, 'kind' => true, 'reason' => 'Kind', 'via' => 'groq'];
ck('cron: once the AI answers, the cron passes it on', BirthdayGifts::moderateHeld() >= 1 && count(BirthdayGifts::wishesFor($A)) === 2);
ck('cron: the cron runs the check', str_contains((string) file_get_contents(AV_ROOT . '/tasks/cron.php'), 'BirthdayGifts::moderateHeld()'));
BirthdayGifts::$moderator = null;
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('held: the Studio decision is a POST, in the management-only list', str_contains($api, "'bday_wishes', 'bday_wish_decide',") && strpos($api, "'bday_wishes', 'bday_wish_decide',") < strpos($api, '$editorAllowed = [')
    && preg_match("~case 'bday_wish_decide': \{[^}]*\\\$method !== 'POST'~", $api) === 1);
ck('wish: shown as sent', BirthdayGifts::celebrating($B)[0]['wished'] || BirthdayGifts::celebrating($B)[1]['wished']);

/* ── Gifts in ────────────────────────────────────────────────────────── */
ck('gift: under ₦200 is refused', !BirthdayGifts::prepare($B, $A, 199)['ok']);
ck('gift: not a whole number is refused', !BirthdayGifts::prepare($B, $A, '250.5')['ok'] && !BirthdayGifts::prepare($B, $A, 'abc')['ok']);
ck('gift: over the cap is refused', !BirthdayGifts::prepare($B, $A, BirthdayGifts::MAX_NAIRA + 1)['ok']);
ck('gift: someone far away cannot give', !BirthdayGifts::prepare($C, $A, 500)['ok']);
ck('gift: nobody gives to themselves', !BirthdayGifts::prepare($A, $A, 500)['ok']);
ck('gift: no money to a minor', !BirthdayGifts::prepare($B, $D, 500)['ok']);
$g1 = BirthdayGifts::prepare($B, $A, 1500, 'Enjoy your day');
ck('gift: ₦1,500 is written down before the checkout', $g1['ok'] && $g1['amount_kobo'] === 150000 && BirthdayGifts::owns($g1['reference']));
ck('gift: pending money is not in the balance', BirthdayGifts::balance($A) === 0);
$ev = ['event' => 'charge.success', 'data' => ['reference' => $g1['reference'], 'currency' => 'NGN', 'amount' => 150000, 'metadata' => []]];
ck('webhook: the charge is a birthday gift, not a donation', PaymentWebhook::classify($ev, PaymentWebhook::facts($ev))['kind'] === PaymentWebhook::BIRTHDAY_GIFT);
ck('webhook: an NGV charge still goes to NGV', PaymentWebhook::classify(['event' => 'charge.success', 'data' => ['reference' => $g1['reference'], 'metadata' => ['ngv_member' => 5]]], ['bday_gift' => true])['kind'] === PaymentWebhook::NGV);
ck('settle: not paid, not counted', !BirthdayGifts::settle($g1['reference'], false, 150000)['ok'] && BirthdayGifts::balance($A) === 0);
ck('settle: less than the gift, not counted', !BirthdayGifts::settle($g1['reference'], true, 149999)['ok'] && BirthdayGifts::balance($A) === 0);
ck('settle: confirmed, counted', BirthdayGifts::settle($g1['reference'], true, 150000)['ok'] && BirthdayGifts::balance($A) === 150000);
ck('settle: twice, counted once', !empty(BirthdayGifts::settle($g1['reference'], true, 150000)['already']) && BirthdayGifts::balance($A) === 150000);
ck('settle: unknown reference', !BirthdayGifts::settle('NOPE-' . $gb, true, 99999)['ok']);
ck('confirm: only the giver can ask', BirthdayGifts::confirm($C, $g1['reference'])['code'] === 'not_found');
$rc = BirthdayGifts::received($A);
ck('wallet: the gift shows with the giver\'s first name and note', count($rc) === 1 && $rc[0]['from'] === 'Bola' && $rc[0]['note'] === 'Enjoy your day');
ck('today: the birthday member sees wishes and gifts', ($mine = BirthdayGifts::mine($A)) !== null && count($mine['wishes']) === 2 && $mine['gifts'] === 1 && $mine['gifts_kobo'] === 150000);
ck('today: not their birthday, nothing', BirthdayGifts::mine($B) === null);

/* ── Money out ───────────────────────────────────────────────────────── */
ck('withdraw: under the minimum is refused', !BirthdayGifts::requestWithdrawal($A, 100, 'GTB', '0123456789', 'Adaeze Gift')['ok']);
ck('withdraw: a bad account number is refused', !BirthdayGifts::requestWithdrawal($A, 500, 'GTB', '12345', 'Adaeze Gift')['ok']);
ck('withdraw: no bank or name is refused', !BirthdayGifts::requestWithdrawal($A, 500, '', '0123456789', 'A')['ok'] && !BirthdayGifts::requestWithdrawal($A, 500, 'GTB', '0123456789', '')['ok']);
ck('withdraw: more than the balance is refused', !BirthdayGifts::requestWithdrawal($A, 1501, 'GTB', '0123456789', 'Adaeze Gift')['ok']);
ck('withdraw: someone with no gifts cannot', !BirthdayGifts::requestWithdrawal($B, 200, 'GTB', '0123456789', 'Bola Near')['ok']);
$w1 = BirthdayGifts::requestWithdrawal($A, 1000, 'GTB', '0123-456-789', 'Adaeze Gift');
ck('withdraw: asked, and held out of the balance', $w1['ok'] && BirthdayGifts::balance($A) === 50000);
ck('withdraw: one at a time', !BirthdayGifts::requestWithdrawal($A, 200, 'GTB', '0123456789', 'Adaeze Gift')['ok']);
ck('withdraw: someone else cannot cancel it', !BirthdayGifts::cancelWithdrawal($B, $w1['id'])['ok']);
ck('withdraw: cancelled, the money comes back', BirthdayGifts::cancelWithdrawal($A, $w1['id'])['ok'] && BirthdayGifts::balance($A) === 150000);
$w2 = BirthdayGifts::requestWithdrawal($A, 1000, 'GTB', '0123456789', 'Adaeze Gift');
ck('staff: nobody approves their own', BirthdayGifts::approve($w2['id'], $A, 'a@x')['code'] === 'own');
ck('staff: paying before approval is refused', BirthdayGifts::markPaid($w2['id'], $E, 'e@x', 'TRF1')['code'] === 'state');
ck('staff: approved by one person', BirthdayGifts::approve($w2['id'], $B, 'b@x')['ok']);
ck('staff: approved cannot be cancelled by the member', !BirthdayGifts::cancelWithdrawal($A, $w2['id'])['ok']);
ck('staff: the approver does not also pay', BirthdayGifts::markPaid($w2['id'], $B, 'b@x', 'TRF1')['code'] === 'same_person');
ck('staff: no transfer reference, not paid', !BirthdayGifts::markPaid($w2['id'], $E, 'e@x', '  ')['ok']);
ck('staff: a second person records the transfer', BirthdayGifts::markPaid($w2['id'], $E, 'e@x', 'TRF-' . $gb)['ok'] && BirthdayGifts::balance($A) === 50000);
ck('staff: paid cannot be rejected', !BirthdayGifts::reject($w2['id'], $E, 'e@x', 'oops')['ok']);
$w3 = BirthdayGifts::requestWithdrawal($A, 500, 'GTB', '0123456789', 'Adaeze Gift');
ck('staff: a rejection needs a reason', !BirthdayGifts::reject($w3['id'], $E, 'e@x', '')['ok']);
ck('staff: rejected, the money comes back', BirthdayGifts::reject($w3['id'], $E, 'e@x', 'The account name does not match.')['ok'] && BirthdayGifts::balance($A) === 50000);
$q = array_column(BirthdayGifts::queue('all'), 'status', 'id');
ck('staff: the queue shows every state', ($q[$w2['id']] ?? '') === 'paid' && ($q[$w3['id']] ?? '') === 'rejected' && ($q[$w1['id']] ?? '') === 'cancelled');
$aud = (int) $gp->query("SELECT COUNT(*) FROM lms_audit WHERE target IN ('gift_withdrawal:{$w2['id']}', 'gift_withdrawal:{$w3['id']}')")->fetchColumn();
ck('staff: approve, pay and reject are audited', $aud >= 3);

/* ── The card, and the wiring ────────────────────────────────────────── */
$png = BirthdayGifts::cardPng('Adaeze', $gyear);
ck('card: a PNG is drawn where GD is', $png === null ? !function_exists('imagettftext') : str_starts_with($png, "\x89PNG"));
if (function_exists('imagecreatetruecolor') && class_exists('Prefs')) {
    $fi = imagecreatetruecolor(800, 597);
    for ($i = 0; $i < 800; $i += 4) imagefilledrectangle($fi, $i, 0, $i + 3, 596, imagecolorallocate($fi, $i % 256, (3 * $i) % 256, 120));
    ob_start(); imagejpeg($fi, null, 85); $fj = (string) ob_get_clean(); imagedestroy($fi);
    $withFace = BirthdayGifts::cardPng('Adaeze', $gyear, $fj);
    ck('card: their photo goes on the card', $withFace !== null && str_starts_with($withFace, "\x89PNG") && $withFace !== $png);
    ck('card: a broken photo still gives the plain card', BirthdayGifts::cardPng('Adaeze', $gyear, 'not an image') === $png);
    $pdir = AV_ROOT . '/uploads/cards'; @mkdir($pdir, 0775, true);
    $pname = 'card-test-' . bin2hex(random_bytes(4)) . '.jpg';
    file_put_contents($pdir . '/' . $pname, $fj);
    Prefs::set($A, 'card_photo', '/uploads/cards/' . $pname);
    ck('card photo: read from this site\'s uploads', BirthdayGifts::cardPhoto($A) === $fj);
    ck('photo source: a Cloudinary upload is allowed', (BirthdayGifts::photoSource('https://res.cloudinary.com/demo/image/upload/v1/cards/card-1.jpg')[0] ?? '') === 'remote');
    ck('photo source: a team photo on this site is allowed', (BirthdayGifts::photoSource('/assets/img/people/babatunde-adeola-400.jpg')[0] ?? '') === 'local' && (BirthdayGifts::photoSource('/uploads/media/p-1.webp')[0] ?? '') === 'local');
    foreach (['/uploads/private/x.jpg', '/assets/img/x.jpg', '/uploads/media/../cards/x.jpg', '/uploads/cards/.htaccess'] as $bad) ck('photo source: refuses ' . $bad, BirthdayGifts::photoSource($bad) === null);
    if (function_exists('av_team_ensure')) av_team_ensure($gp);
    if (Database::tableExists('team')) {
        $tmail = 'bg' . $A . '@example.test';
        try { $gp->prepare("DELETE FROM team WHERE email = ?")->execute([$tmail]);
              $gp->prepare("INSERT INTO team (name, email, photo_url, active) VALUES (?, ?, ?, 1)")->execute(['Adaeze Team', $tmail, '/assets/img/people/babatunde-adeola-400.jpg']); } catch (Throwable $e) {}
        Prefs::set($A, 'card_photo', '');
        ck('photo: with no card photo, their team profile photo is used', BirthdayGifts::photoUrl($A) === '/assets/img/people/babatunde-adeola-400.jpg' && BirthdayGifts::hasPhoto($A) && str_starts_with((string) BirthdayGifts::cardPhoto($A), "\xFF\xD8"));
        $gp->prepare("UPDATE team SET photo_url = 'https://example.com/me.jpg' WHERE email = ?")->execute([$tmail]);
        ck('photo: a team photo from elsewhere is not fetched', BirthdayGifts::photoUrl($A) === '' && !BirthdayGifts::hasPhoto($A));
        $gp->prepare("DELETE FROM team WHERE email = ?")->execute([$tmail]);
    }
    ck('photo source: an upload here is allowed', (BirthdayGifts::photoSource('/uploads/cards/card-1-2026.jpg')[0] ?? '') === 'local');
    foreach (['/uploads/cards/../../assets/img/people/babatunde-adeola-400.jpg', '/uploads/cards/sub/x.jpg', '/uploads/cards/x.php', 'https://example.com/me.jpg', 'http://res.cloudinary.com/demo/image/upload/a.jpg',
              'https://res.cloudinary.com.evil.test/demo/image/upload/a.jpg', 'https://evil.test/res.cloudinary.com/demo/image/upload/a.jpg', 'https://evil.test/go/https://res.cloudinary.com/demo/image/upload/a.jpg', 'https://res.cloudinary.com/demo/image/upload/../../a.jpg'] as $bad) {
        ck('photo source: refuses ' . $bad, BirthdayGifts::photoSource($bad) === null);
    }
    foreach (['/uploads/cards/../../assets/img/people/babatunde-adeola-400.jpg', '/uploads/cards/../../config.php', '/uploads/../config.php', 'https://example.com/me.jpg', 'http://res.cloudinary.com/x/image/upload/a.jpg', 'file:///etc/passwd', 'https://res.cloudinary.com.evil.test/x/image/upload/a.jpg'] as $bad) {
        Prefs::set($A, 'card_photo', $bad);
        ck('card photo: refuses ' . $bad, BirthdayGifts::cardPhoto($A) === null);
    }
    Prefs::set($A, 'card_photo', '');
    ck('card photo: none, null', BirthdayGifts::cardPhoto($A) === null);
    @unlink($pdir . '/' . $pname);
}
ck('card: the download uses their own photo only', str_contains((string) file_get_contents(AV_ROOT . '/portal/birthday-card.php'), "BirthdayGifts::cardPhoto((int) \$u['id'])"));
$code = (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', (string) file_get_contents(AV_ROOT . '/lib/BirthdayGifts.php'));
ck('card: no sign anywhere in gifts', !preg_match('/Alignment::|zodiac|signOf/i', $code));
$bc = (string) file_get_contents(AV_ROOT . '/portal/birthday-card.php');
ck('card: only the member, only on their birthday', str_contains($bc, "Birthdays::isOn((int) \$u['id'], \$day)"));
$bp = (string) file_get_contents(AV_ROOT . '/portal/birthday.php');
ck('endpoint: the member\'s own id, CSRF-checked and rate-limited', str_contains($bp, "av_require_write(\$uid, 'birthday'") && !preg_match('/\$in\[.(from|uid|user_id)/', $bp));
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
$slice = static function (string $src, string $start): string { $a = strpos($src, $start); return $a === false ? '' : substr($src, $a, strpos($src, '];', $a) - $a); };
ck('studio: payouts are management-only and need the money trust', str_contains($slice($api, '$managementOnly = ['), "'bday_payouts', 'bday_payout_decide'") && str_contains($slice($api, '$moneyOnly = ['), "'bday_payouts', 'bday_payout_decide'"));
ck('studio: a decision is a POST, as the signed-in member', (bool) preg_match("~case 'bday_payout_decide':\\s*\\n(?:\\s*/\\*.*?\\*/\\s*\\n)?\\s*if \\(\\\$method !== 'POST'\\)~s", $api) && str_contains($api, 'BirthdayGifts::approve($wid, $meId'));
$tv = (string) file_get_contents(AV_ROOT . '/portal/views/today.php');
ck('today: on the day, the birthday block sits under the greeting, above the task bar and the list (ADR 0137)', strpos($tv, 'id="hvBday"') > strpos($tv, 'class="hv-hero"') && strpos($tv, 'id="hvBday"') < strpos($tv, '<div class="hv-ask">') && str_contains($tv, 'id="hvBdayBadge"'));
ck('wallet: gift money and withdrawals are on the wallet', str_contains((string) file_get_contents(AV_ROOT . '/portal/views/wallet.php'), 'id="walletGifts"'));
$gClean();
