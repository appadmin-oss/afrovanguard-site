<?php
/**
 * tests/exchange.test.php — members' needs and offers, matched by skill and checked by
 * staff, the business directory, and ideas for improving Afrovanguard (lib/MemberExchange.php,
 * lib/MemberPicks.php, ADR 0127).
 *
 * Proven: every refusal on posting (kind, category, skill, length, links, emails, phone and
 * account numbers, the limit); nobody sees a post before staff show it; staff never decide
 * their own, a decline needs a reason, a post is decided once, and each decision is audited;
 * a shown need with a skill reaches the members who list it (poster's centre first, never
 * the poster) and is marked as a match for them only; answers are one each, never to one's
 * own post, and read only by the poster; only the poster closes it; old posts close; the
 * directory lists only businesses whose owner ticked it, with a name and a sector; an idea
 * can be an improvement.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$xp = Database::pdo();
MemberExchange::ensure(); MemberDetails::ensure(); MemberRoster::ensure(); MemberPicks::ensure();
$xb = 950000 + random_int(1, 9999) * 10;
[$P, $H, $F, $N, $S] = [$xb + 1, $xb + 2, $xb + 3, $xb + 4, $xb + 5];   // poster, helper (same centre, has the skill), far (has it), no skill, staff
$xClean = static function () use ($xp, $P, $H, $F, $N, $S): void {
    $in = implode(',', [$P, $H, $F, $N, $S]);
    foreach (["DELETE FROM member_exchange_replies WHERE user_id IN ($in) OR post_id IN (SELECT id FROM member_exchange_posts WHERE user_id IN ($in))",
              "DELETE FROM member_exchange_posts WHERE user_id IN ($in)", "DELETE FROM member_details WHERE user_id IN ($in)", "DELETE FROM member_tags WHERE user_id IN ($in)",
              "DELETE FROM member_project_ideas WHERE user_id IN ($in)", "DELETE FROM member_profiles WHERE user_id IN ($in)",
              "DELETE FROM user_notifications WHERE user_id IN ($in)", "DELETE FROM lms_users WHERE id IN ($in)"] as $q) {
        try { $xp->exec($q); } catch (Throwable $e) {}
    }
};
$xClean();
foreach ([$P => 'Pelumi Poster', $H => 'Halima Helper', $F => 'Femi Far', $N => 'Ngozi None', $S => 'Sade Staff'] as $id => $nm) {
    $xp->prepare('INSERT INTO lms_users (id, name, email, password_hash, role, status) VALUES (?,?,?,?,?,?)')->execute([$id, $nm, 'ex' . $id . '@example.test', 'x', 'member', 'active']);
}
foreach ([$P => 'Excentre' . $xb, $H => 'Excentre' . $xb, $F => 'Far' . $xb, $N => 'Excentre' . $xb, $S => 'Excentre' . $xb] as $id => $ctr) {
    $xp->prepare('INSERT INTO member_profiles (user_id, centre) VALUES (?, ?)')->execute([$id, $ctr]);
}
$det = ['education' => '', 'days' => [], 'hours' => '', 'mode' => '', 'history' => '', 'interests' => [], 'birthday_show' => 'office', 'consent' => true, 'consent_version' => MemberDetails::CONSENT_VERSION];
ck('setup: the helper, the far member and the poster list Writing', MemberDetails::save($H, ['skills' => ['writing']] + $det)['ok'] && MemberDetails::save($F, ['skills' => ['writing']] + $det)['ok']
   && MemberDetails::save($P, ['skills' => ['writing']] + $det)['ok']);
$audit = static function (string $action, int $uid) use ($xp): int {
    $st = $xp->prepare('SELECT COUNT(*) FROM lms_audit WHERE action = ? AND target = ?'); $st->execute([$action, 'member:' . $uid]); return (int) $st->fetchColumn();
};

/* ── Posting ─────────────────────────────────────────────────────────── */
$need = ['kind' => 'need', 'category' => 'work', 'skill' => 'writing', 'title' => 'Help with my CV for a bank job', 'body' => 'I have an interview soon.'];
ck('post: signed out is refused', !MemberExchange::post(0, $need)['ok']);
ck('post: an unknown kind is refused', !MemberExchange::post($P, ['kind' => 'sell'] + $need)['ok']);
ck('post: an unknown category is refused', !MemberExchange::post($P, ['category' => 'loans'] + $need)['ok']);
ck('post: an unknown skill is refused', !MemberExchange::post($P, ['skill' => 'hacking'] + $need)['ok']);
ck('post: a short title is refused', !MemberExchange::post($P, ['title' => 'CV'] + $need)['ok']);
ck('post: a long title is refused', !MemberExchange::post($P, ['title' => str_repeat('a', MemberExchange::TITLE[1] + 1)] + $need)['ok']);
ck('post: a long body is refused', !MemberExchange::post($P, ['body' => str_repeat('a', MemberExchange::BODY_MAX + 1)] + $need)['ok']);
ck('post: a link is refused', !MemberExchange::post($P, ['body' => 'see www.mycv.com'] + $need)['ok']);
ck('post: an email is refused', !MemberExchange::post($P, ['body' => 'mail me at p@x'] + $need)['ok']);
$acct = MemberExchange::post($P, ['body' => 'Send to 0123456789 please'] + $need);
ck('post: an account or phone number is refused, and money is sent elsewhere', !$acct['ok'] && str_contains($acct['error'], 'Finance requests'));
$p1 = MemberExchange::post($P, $need);
ck('post: a need with a skill is sent for checking', $p1['ok'] && MemberExchange::mine($P)[0]['status'] === 'pending');
$id1 = (int) $p1['id'];
ck('post: nobody sees it before staff check it', !in_array($id1, array_column(MemberExchange::board($H), 'id'), true));
$p2 = MemberExchange::post($P, ['kind' => 'offer', 'category' => 'skills', 'skill' => '', 'title' => 'I can teach Excel basics', 'body' => '']);
$p3 = MemberExchange::post($P, ['kind' => 'need', 'category' => 'food', 'skill' => '', 'title' => 'Foodstuff for my mother', 'body' => '']);
ck('post: no more than the limit open', $p2['ok'] && $p3['ok'] && !MemberExchange::post($P, ['title' => 'One more thing please'] + $need)['ok']);

/* ── Staff check ─────────────────────────────────────────────────────── */
ck('check: it is in the staff queue', in_array($id1, array_column(MemberExchange::queue(), 'id'), true));
ck('check: nobody decides their own post', !MemberExchange::decide($id1, true, '', 'ex' . $P . '@example.test', $P)['ok']);
ck('check: a decline needs a reason', !MemberExchange::decide($id1, false, 'no', 'staff', $S)['ok']);
$d1 = MemberExchange::decide($id1, true, '', 'ex' . $S . '@example.test', $S);
ck('check: shown to members', $d1['ok'] && $d1['status'] === 'open');
ck('check: decided once', !MemberExchange::decide($id1, false, 'Too late now', 'staff', $S)['ok']);
ck('check: audited', $audit('exchange_shown', $P) === 1);
ck('check: a declined post says why', MemberExchange::decide((int) $p3['id'], false, 'Please ask through the welfare desk', 'staff', $S)['ok']
   && array_values(array_filter(MemberExchange::mine($P), fn($x) => $x['id'] === (int) $p3['id']))[0]['reason'] === 'Please ask through the welfare desk'
   && $audit('exchange_declined', $P) === 1);
ck('check: a declined post is never shown', !in_array((int) $p3['id'], array_column(MemberExchange::board($N), 'id'), true));

/* ── Matching ────────────────────────────────────────────────────────── */
ck('match: both members with the skill were told, the poster’s centre first', $d1['matched'] === 2 && MemberExchange::matchesFor($P, 'writing') === [$H, $F]);
ck('match: never the poster', !in_array($P, MemberExchange::matchesFor($P, 'writing'), true));
$bell = $xp->prepare("SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE 'A member needs your%'");
$bell->execute([$N]); $noBell = (int) $bell->fetchColumn();
$bell->execute([$H]);
ck('match: the bell went to the helper, not to someone without the skill', (int) $bell->fetchColumn() === 1 && $noBell === 0);
$hb = MemberExchange::board($H);
ck('match: marked as a match for the helper, first', ($hb[0]['id'] ?? 0) === $id1 && $hb[0]['match'] === true);
ck('match: not marked for someone without the skill', (array_values(array_filter(MemberExchange::board($N), fn($x) => $x['id'] === $id1))[0]['match'] ?? true) === false);
ck('board: the poster does not see their own post there', !in_array($id1, array_column(MemberExchange::board($P), 'id'), true));
ck('board: says only the first name and centre', ($hb[0]['from'] ?? '') === 'Pelumi' && $hb[0]['centre'] === 'Excentre' . $xb && !isset($hb[0]['email']));

/* ── Answers ─────────────────────────────────────────────────────────── */
ck('reply: not to one’s own post', !MemberExchange::reply($P, $id1, 'Me')['ok']);
ck('reply: not to a post that is not shown', !MemberExchange::reply($H, (int) $p2['id'], 'I would like this')['ok']);
ck('reply: no phone numbers', !MemberExchange::reply($H, $id1, 'Call 0803 123 4567')['ok']);
ck('reply: an answer is sent', MemberExchange::reply($H, $id1, 'I review CVs. Saturday after the meeting?')['ok']);
ck('reply: one each', !MemberExchange::reply($H, $id1, 'Again')['ok']);
$mine = array_values(array_filter(MemberExchange::mine($P), fn($x) => $x['id'] === $id1))[0];
ck('reply: the poster reads it, with the helper’s first name and centre', ($mine['replies'][0]['from'] ?? '') === 'Halima' && $mine['replies'][0]['centre'] === 'Excentre' . $xb);
ck('reply: the poster gets a bell', (function () use ($xp, $P): bool { $s = $xp->prepare("SELECT 1 FROM user_notifications WHERE user_id = ? AND title LIKE 'Halima can help with:%'"); $s->execute([$P]); return (bool) $s->fetchColumn(); })());
ck('reply: the helper sees that they answered', array_values(array_filter(MemberExchange::board($H), fn($x) => $x['id'] === $id1))[0]['answered'] === true);
ck('reply: others never see the answers', !isset(MemberExchange::board($N)[0]['replies']));

/* ── Closing ─────────────────────────────────────────────────────────── */
ck('close: someone else cannot', !MemberExchange::close($H, $id1)['ok']);
ck('close: the poster can', MemberExchange::close($P, $id1)['ok'] && !in_array($id1, array_column(MemberExchange::board($H), 'id'), true));
$xp->prepare("UPDATE member_exchange_posts SET created_at = ? WHERE id = ?")->execute([gmdate('Y-m-d H:i:s', time() - (MemberExchange::OPEN_DAYS + 1) * 86400), (int) $p2['id']]);
MemberExchange::expire();
ck('close: posts close themselves after ' . MemberExchange::OPEN_DAYS . ' days', MemberExchange::mine($P)[0]['status'] === 'closed' || array_values(array_filter(MemberExchange::mine($P), fn($x) => $x['id'] === (int) $p2['id']))[0]['status'] === 'closed');

/* ── The business directory ──────────────────────────────────────────── */
$biz = ['business_name' => 'Halima Prints ' . $xb, 'business_sector' => 'creative', 'business_about' => 'T-shirts and banners in Ikorodu', 'skills' => ['writing']];
MemberDetails::save($H, $biz + ['business_listed' => false] + $det);
$names = static fn(array $l): array => array_column($l, 'name');
ck('directory: a business not ticked for listing is not there', !in_array('Halima Prints ' . $xb, $names(MemberExchange::businesses()), true));
MemberDetails::save($H, $biz + ['business_listed' => true] + $det);
$all = MemberExchange::businesses();
ck('directory: once ticked, it is', in_array('Halima Prints ' . $xb, $names($all), true));
ck('directory: by sector', in_array('Halima Prints ' . $xb, $names(MemberExchange::businesses('creative')), true) && !in_array('Halima Prints ' . $xb, $names(MemberExchange::businesses('agriculture')), true));
ck('directory: by a word', in_array('Halima Prints ' . $xb, $names(MemberExchange::businesses('', 'banners')), true) && !in_array('Halima Prints ' . $xb, $names(MemberExchange::businesses('', 'zzzq')), true));
ck('directory: the owner’s first name only', (array_values(array_filter($all, fn($b) => $b['name'] === 'Halima Prints ' . $xb))[0]['owner'] ?? '') === 'Halima');
$xp->prepare("UPDATE lms_users SET status = 'suspended' WHERE id = ?")->execute([$H]);
ck('directory: not for a member who is no longer active', !in_array('Halima Prints ' . $xb, $names(MemberExchange::businesses()), true));

/* ── Ideas ───────────────────────────────────────────────────────────── */
$idea = ['title' => 'Monthly feedback forms', 'summary' => 'A short form after each meeting so leaders hear what members thought.'];
ck('idea: an unknown kind is refused', !MemberPicks::proposeIdea($N, ['kind' => 'rant'] + $idea)['ok']);
$i1 = MemberPicks::proposeIdea($N, ['kind' => 'improvement'] + $idea);
ck('idea: an improvement is kept as one', $i1['ok'] && (MemberPicks::forMember($N)['ideas'][0]['kind'] ?? '') === 'improvement');
ck('idea: left out, it is a project (the joining step)', MemberPicks::proposeIdea($N, ['title' => 'Reading club for teens', 'summary' => 'Teens read one book a month and meet to talk about it.'])['ok']
   && MemberPicks::forMember($N)['ideas'][0]['kind'] === 'project');
ck('idea: staff see the kind', in_array('improvement', array_column(array_filter(MemberPicks::queue()['ideas'], fn($x) => (int) $x['user_id'] === $N), 'kind'), true));

$xClean();
