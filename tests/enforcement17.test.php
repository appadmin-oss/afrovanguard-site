<?php
/**
 * tests/enforcement17.test.php — fairness audit, batch D.
 *
 *   • The phone sign-in fine was on by default: a fine nobody had decided to
 *     charge. It is now off until somebody switches it on.
 *   • Placing a member in an income bracket — which scales every Quest fine
 *     they get, up to ten times — told them nothing; nor did changing the
 *     bracket's terms. Both are now told.
 *   • A pause stops the programme fee being worked off, and those days are
 *     never credited back, but the member was not told. Pausing and resuming
 *     are now told.
 *
 * Behaviour only. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e17 = Database::pdo();
QuestMoney::ensure(); Conduct::ensure();
$e17User = static function (string $name) use ($e17): int {
    $e17->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, 'u' . bin2hex(random_bytes(4)) . '@p17.test', 'x', 'member', 'active']);
    return (int) $e17->lastInsertId();
};
$e17Told = static function (int $id, string $like) use ($e17): bool {
    $st = $e17->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE ?');
    $st->execute([$id, $like]);
    return (int) $st->fetchColumn() > 0;
};
$e17Body = static function (int $id, string $like) use ($e17): string {
    $st = $e17->prepare('SELECT body FROM user_notifications WHERE user_id = ? AND title LIKE ? ORDER BY id DESC LIMIT 1');
    $st->execute([$id, $like]);
    return (string) $st->fetchColumn();
};

/* ── No fine nobody chose ────────────────────────────────────────────── */
$was = AvRules::bool('gate.fine_phone_signin');
AvRules::reset('gate.fine_phone_signin', 'test');
ck('enforcement P17: the phone sign-in fine is off by default', GateAttendance::finesPhoneSignin() === false);
AvRules::save(['gate.fine_phone_signin' => $was ? '1' : '0'], 'test');

/* ── A bracket is told ───────────────────────────────────────────────── */
$cm = $e17User('Committee Seventeen');
$e17->prepare(Database::insertIgnore('compliance_members', ['user_id', 'added_by', 'created_at']))->execute([$cm, 'test', gmdate('Y-m-d H:i:s')]);
$by = ['id' => $cm, 'email' => 'c@p17.test'];
$b = QuestMoney::saveBracket(['label' => 'Top Seventeen', 'min_income' => '500000', 'point_value' => '50', 'fine_pct' => '300'], $by);
$m = $e17User('Bracketed Seventeen');
QuestMoney::setMemberBracket($m, (int) $b['id'], $by);
ck('enforcement P17: a member placed in a bracket is told', $e17Told($m, 'Your Quest income bracket: Top Seventeen%'));
ck('enforcement P17: …with what it does to their fines, and how to challenge it', str_contains($e17Body($m, 'Your Quest income bracket: %'), '300%')
   && str_contains($e17Body($m, 'Your Quest income bracket: %'), 'tell the compliance committee'));
QuestMoney::saveBracket(['id' => $b['id'], 'label' => 'Top Seventeen', 'min_income' => '500000', 'point_value' => '50', 'fine_pct' => '400'], $by);
ck('enforcement P17: its members are told when its fines change', str_contains($e17Body($m, 'Your Quest income bracket has changed%'), '400%'));
QuestMoney::setMemberBracket($m, 0, $by);
ck('enforcement P17: …and when they are taken out of it', $e17Told($m, 'Your Quest income bracket has been removed%'));

/* ── A pause is told ─────────────────────────────────────────────────── */
$p = $e17User('Paused Seventeen');
NgvMember::ensureParticipant($p, ['name' => 'Paused Seventeen', 'email' => 'paused17@p17.test']);
NgvMember::setAdmin($p, ['status' => 'active']);
NgvMember::setAdmin($p, ['status' => 'paused']);
ck('enforcement P17: a paused member is told', $e17Told($p, 'Your NextGen Vanguard place is paused%'));
ck('enforcement P17: …including that the programme fee is not worked off meanwhile', str_contains($e17Body($p, 'Your NextGen Vanguard place is paused%'), 'not worked off'));
NgvMember::setAdmin($p, ['status' => 'active']);
ck('enforcement P17: …and told when it resumes', $e17Told($p, 'Your NextGen Vanguard place is active again%'));
