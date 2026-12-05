<?php
/**
 * tests/enforcement16.test.php — fairness audit, batch C.
 *
 *   • A fine's copy to a child's parent and to a support person went only when
 *     the desk ticked "email them", which is about the member's own inbox; a
 *     parent has no portal. It now always goes, without the desk's note.
 *   • The Quest overdue sweep judged a week's balance by everything the member
 *     owed, so a fine posted after that week kept it open and raised an overdue
 *     suspension for it. It now counts only fines dated up to the week's end.
 *   • A declined promotion was only written in the audit log: the member was
 *     never told, and had no way to ask for the review Art. V §4 gives them.
 *
 * Behaviour only. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e16 = Database::pdo();
Sanctions::ensure(); Conduct::ensure(); QuestMoney::ensure(); QuestDesk::ensurePromotions();
$e16User = static function (string $name) use ($e16): int {
    $e16->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, 'u' . bin2hex(random_bytes(4)) . '@p16.test', 'x', 'member', 'active']);
    return (int) $e16->lastInsertId();
};
$e16Enrol = static function (int $id): void {
    NgvDb::pdo()->prepare("INSERT INTO ngv_participants (member_id, name, email, status, start_date, created_at, updated_at) VALUES (?, ?, ?, 'active', '2026-01-05', '2026-01-05', '2026-01-05')")
        ->execute([$id, 'P' . $id, 'p' . $id . '@p16.test']);
};
$e16Committee = static function (int $id) use ($e16): array {
    $e16->prepare(Database::insertIgnore('compliance_members', ['user_id', 'added_by', 'created_at']))->execute([$id, 'test', gmdate('Y-m-d H:i:s')]);
    return ['id' => $id, 'email' => 'c' . $id . '@p16.test'];
};
$e16Told = static function (int $id, string $like) use ($e16): bool {
    $st = $e16->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE ?');
    $st->execute([$id, $like]);
    return (int) $st->fetchColumn() > 0;
};
$admin = $e16User('Admin Sixteen');

$sent = [];
$cap = static function (array $m) use (&$sent): bool { $sent[] = $m; return true; };
$mailWas = getenv('AV_MAIL_DISABLED');
putenv('AV_MAIL_DISABLED=0');
Mailer::fakeRoads(['smtp' => $cap, 'resend' => $cap, 'relay' => $cap, 'host' => $cap]);
$to = static function (string $addr) use (&$sent): array {
    return array_values(array_filter($sent, static fn($m) => str_contains(strtolower(json_encode($m['to'] ?? '')), strtolower($addr))));
};

/* ── The support person hears of a fine whatever the email box says ──── */
$fm = $e16User('Fined Sixteen'); $e16Enrol($fm);
$sent = [];
SupportPerson::set($fm, 'Friend Sixteen', 'friend16@p16.test');
preg_match('/support-person\.php\?m=(\d+)&(?:amp;)?t=([a-f0-9]{40})/', stripslashes(json_encode($to('friend16@p16.test'), JSON_UNESCAPED_SLASHES)), $mm);
SupportPerson::confirm((int) ($mm[1] ?? 0), (string) ($mm[2] ?? ''));
$sent = [];
NgvFines::issue($fm, 'conduct', 1500, 'Pushed Tunde Bakare in the queue', gmdate('Y-m-d'), false, $admin);
$copy = $to('friend16@p16.test');
ck('enforcement P16: with the email box unticked, the support person is still told of the fine', count($copy) === 1 && str_contains(json_encode($copy), '1,500'));
ck('enforcement P16: …but not the desk’s note, which can name other people', !str_contains(json_encode($copy), 'Tunde'));
ck('enforcement P16: the member’s own inbox follows the box', count(array_filter($sent, static fn($m) => !str_contains(json_encode($m['to'] ?? ''), 'friend16'))) === 0);

/* ── A week is judged by that week's fines ───────────────────────────── */
$moneyWas = AvRules::bool('quest.money_enabled');
AvRules::save(['quest.money_enabled' => '1'], 'test');
$week = '2026W40';   // 28 Sep – 4 Oct 2026
$rec = static function (int $m) use ($e16, $week): int {
    $e16->prepare("INSERT INTO quest_reconciliations (month, member_id, status, due_on, balance, created_at) VALUES (?, ?, 'open', '2026-10-11', 2000, ?)")
        ->execute([$week, $m, gmdate('Y-m-d H:i:s')]);
    return (int) $e16->lastInsertId();
};
$recStatus = static fn(int $id): string => (string) $e16->query('SELECT status FROM quest_reconciliations WHERE id = ' . $id)->fetchColumn();
$late = $e16User('Later Fine Sixteen'); $e16Enrol($late);
NgvFines::issue($late, 'conduct', 2000, 'In week 40', '2026-10-01', false, $admin);
NgvLedger::payment($late, 'fine', 2000, ['method' => 'cash'], 1);
NgvFines::issue($late, 'conduct', 800, 'Weeks later', '2026-11-20', false, $admin);
$owes = $e16User('Still Owes Sixteen'); $e16Enrol($owes);
NgvFines::issue($owes, 'conduct', 2000, 'In week 40', '2026-10-01', false, $admin);
$r1 = $rec($late); $r2 = $rec($owes);
QuestMoney::sweep(true);
ck('enforcement P16: a week paid off settles, though a later fine is owed', $recStatus($r1) === 'settled');
ck('enforcement P16: …and raises no overdue suspension for that later fine', (int) $e16->query("SELECT COUNT(*) FROM quest_suggestions WHERE member_id = {$late} AND kind = 'suspension'")->fetchColumn() === 0);
ck('enforcement P16: a week still unpaid is overdue, as before', $recStatus($r2) === 'overdue');
AvRules::save(['quest.money_enabled' => $moneyWas ? '1' : '0'], 'test');

/* ── A declined promotion is told, and can be reviewed ───────────────── */
$evidence = 'Led the reading circle for eight weeks and mentored two newer members.';
$pm = $e16User('Promo Sixteen'); Levels::set($pm, 'O', 'test');
$c1 = $e16Committee($e16User('Recommends Sixteen'));
$c2 = $e16Committee($e16User('Assesses Sixteen'));
$c3 = $e16Committee($e16User('Reviews Sixteen'));
QuestDesk::recommend($pm, 'A', $c1, $evidence);
$recId = (int) QuestDesk::pendingPromotion($pm)['id'];
$sent = [];
QuestDesk::declinePromotion($pm, $c2, 'Not yet: attendance this month is below the bar.');
ck('enforcement P16: a member whose promotion is declined is told, with why', $e16Told($pm, 'Not promoted to%')
   && count(array_filter($to((string) $e16->query("SELECT email FROM lms_users WHERE id = $pm")->fetchColumn()), static fn($m) => str_contains(json_encode($m), 'below the bar'))) === 1);
$prRec = QuestDesk::promotionRec($recId);
ck('enforcement P16: …and may ask for a review, for the appeal window', QuestDesk::reviewOpenUntil($prRec) !== '');
ck('enforcement P16: somebody else cannot ask for them', empty(QuestDesk::askPromotionReview($c1['id'], $recId, 'I think they deserved it, honestly and truly.')['ok']));
ck('enforcement P16: grounds are needed', empty(QuestDesk::askPromotionReview($pm, $recId, 'unfair')['ok']));
ck('enforcement P16: the member asks for a review', !empty(QuestDesk::askPromotionReview($pm, $recId, 'I missed two sessions with a doctor’s note; I sent it to the office.')['ok']));
ck('enforcement P16: …once', empty(QuestDesk::askPromotionReview($pm, $recId, 'I missed two sessions with a doctor’s note; I sent it to the office.')['ok']));
ck('enforcement P16: the review shows on the desk, and somebody uninvolved is told', count(array_filter(QuestDesk::reviewsOpen(), static fn($r) => (int) $r['id'] === $recId)) === 1
   && $e16Told($c3['id'], 'To review: a declined promotion%') && !$e16Told($c2['id'], 'To review: a declined promotion%'));
$finding = 'Saw the doctor’s note on file; attendance is above the bar without those days.';
ck('enforcement P16: whoever declined it cannot hear the review', empty(QuestDesk::hearPromotionReview($recId, $c2, 'promoted', $finding)['ok']));
ck('enforcement P16: nor whoever recommended it', empty(QuestDesk::hearPromotionReview($recId, $c1, 'promoted', $finding)['ok']));
ck('enforcement P16: nor somebody outside the committee', empty(QuestDesk::hearPromotionReview($recId, ['id' => $admin, 'email' => 'a@p16.test'], 'promoted', $finding)['ok']));
ck('enforcement P16: somebody uninvolved promotes on review', !empty(QuestDesk::hearPromotionReview($recId, $c3, 'promoted', $finding)['ok']) && Levels::of($pm) === 'A');
ck('enforcement P16: …and the member is told', $e16Told($pm, 'Review: you have been promoted%'));
ck('enforcement P16: a review is heard once', empty(QuestDesk::hearPromotionReview($recId, $c3, 'upheld', $finding)['ok']));

$pm2 = $e16User('Promo Two Sixteen'); Levels::set($pm2, 'O', 'test');
QuestDesk::recommend($pm2, 'A', $c1, $evidence);
$rec2 = (int) QuestDesk::pendingPromotion($pm2)['id'];
QuestDesk::declinePromotion($pm2, $c2, 'Not yet: no projects finished this term.');
QuestDesk::askPromotionReview($pm2, $rec2, 'I finished the garden project; it was signed off in October.');
QuestDesk::hearPromotionReview($rec2, $c3, 'upheld', 'The garden project was signed off in December, after the assessment.');
ck('enforcement P16: upheld on review, the level stays and the member is told', Levels::of($pm2) === 'O' && $e16Told($pm2, 'Review: the decision on your promotion stands%'));
$pm3 = $e16User('Promo Three Sixteen'); Levels::set($pm3, 'O', 'test');
QuestDesk::recommend($pm3, 'A', $c1, $evidence);
$rec3 = (int) QuestDesk::pendingPromotion($pm3)['id'];
QuestDesk::declinePromotion($pm3, $c2, 'Not yet: no projects finished this term.');
Sanctions::$nowForTests = time() + (Sanctions::appealDays() + 1) * 86400;
ck('enforcement P16: after the window, no review can be asked', empty(QuestDesk::askPromotionReview($pm3, $rec3, 'I finished the garden project; it was signed off in October.')['ok']));
Sanctions::$nowForTests = null;

Mailer::fakeRoads(null);
if ($mailWas === false) putenv('AV_MAIL_DISABLED'); else { putenv('AV_MAIL_DISABLED=' . $mailWas); $_ENV['AV_MAIL_DISABLED'] = $mailWas; }
