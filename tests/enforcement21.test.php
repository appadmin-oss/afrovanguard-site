<?php
/**
 * tests/enforcement21.test.php — fairness audit, batch H.
 *
 *   • An NGV journey (level, scores, modules) could be set on one's own
 *     record; each save deleted the old row, so nothing said what it had
 *     been or who changed it; and the member was not told.
 *   • Anyone who scanned a card was told a place was "paused" or a
 *     membership had "lapsed": private, and not theirs to know.
 *
 * Behaviour, plus one route check. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e21 = Database::pdo();
$e21User = static function (string $name) use ($e21): int {
    $e21->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, 'u' . bin2hex(random_bytes(4)) . '@p21.test', 'x', 'member', 'active']);
    return (int) $e21->lastInsertId();
};
$e21Told = static function (int $id, string $like) use ($e21): int {
    $st = $e21->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE ?');
    $st->execute([$id, $like]);
    return (int) $st->fetchColumn();
};
$staff = $e21User('Staff Twentyone');

/* ── A journey keeps its history, and is told ────────────────────────── */
$j = $e21User('Journey Twentyone');
ck('enforcement P21: nobody sets their own journey', (NgvJourney::set($j, ['level' => 2], $j)['code'] ?? '') === 'own_account');
$src = (string) file_get_contents(AV_ROOT . '/academy/ngv/members.php');
ck('enforcement P21: the member desk refuses it on one’s own account too', (bool) preg_match("/in_array\\(\\\$act, \\[[^\\]]*'journey_set'[^\\]]*\\], true\\)\\s*&& \\(\\\$no = NgvLedger::selfDealing/", $src));
NgvJourney::set($j, ['level' => 3, 'score:character' => [80, 'Two commendations']], $staff);
NgvJourney::set($j, ['level' => 2], $staff);
$h = NgvJourney::history($j);
ck('enforcement P21: what a value was, and who changed it, is kept', count($h) === 3 && (int) $h[0]['old_value'] === 3 && (int) $h[0]['new_value'] === 2 && (int) $h[0]['changed_by'] === $staff);
ck('enforcement P21: the member is told each time something moves', $e21Told($j, 'Your NGV journey was updated%') === 2);
NgvJourney::set($j, ['level' => 2], $staff);
ck('enforcement P21: saving the same value again is not a change', count(NgvJourney::history($j)) === 3 && $e21Told($j, 'Your NGV journey was updated%') === 2);
ck('enforcement P21: the current value is the last one set', (NgvJourney::raw($j)['level']['value'] ?? -1) === 2);

/* ── A stranger is told whether this is a member, not why ────────────── */
$p = $e21User('Paused Twentyone');
NgvMember::ensureParticipant($p, ['name' => 'Paused Twentyone', 'email' => 'paused21@p21.test']);
NgvMember::setAdmin($p, ['status' => 'active']);
NgvMember::setAdmin($p, ['status' => 'paused']);
$u = NgvCard::user($p);
$st = NgvCard::standing($u);
ck('enforcement P21: staff still see that a place is paused', $st['code'] === 'paused' && $st['label'] === 'Paused');
ck('enforcement P21: a stranger scanning the card is not told it is paused', !str_contains(strtolower($st['public']), 'paus'));
$card = (string) file_get_contents(AV_ROOT . '/lib/NgvCard.php');
$pubs = [];
foreach (explode("\n", $card) as $line) {
    if (str_contains($line, 'return $s(') && preg_match("/, '([^']*)'\\);\\s*(?:\\}|$)/", $line, $mm)) $pubs[] = $mm[1];
}
ck('enforcement P21: no public wording names a pause or a lapse', count($pubs) >= 8 && !array_filter($pubs, static fn($x) => (bool) preg_match('/paus|laps/i', $x)));
