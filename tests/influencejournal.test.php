<?php
/**
 * tests/influencejournal.test.php — territories and the Influence Journal
 * (lib/InfluenceJournal.php, COI Phase 4, ADR 0016).
 *
 * ── WHAT IS WORTH PINNING HERE ──────────────────────────────────────────────
 *   • A private entry never reaches anyone but its author: not the Lead, not staff.
 *   • A Lead reads only what a member shared with them, and only while the
 *     member is still in their circle; a new Lead does not inherit it.
 *   • A shareable story needs consent, and changing the kind withdraws it.
 *   • Only the author edits or deletes; only real territories, and only the
 *     member's own, tag a record; only the member or the Lead tags a commitment.
 *
 * Run via tests/run.php (provides ck() and reset_users()).
 */
declare(strict_types=1);

reset_users();
$db = Database::pdo();
CircleSessions::ensure();
InfluenceJournal::ensure();
foreach (['circles', 'circle_members', 'circle_sessions', 'circle_move_requests', 'mentorships', 'mentor_sessions', 'mentor_profiles',
          'member_territories', 'influence_journal'] as $t) {
    try { $db->exec('DELETE FROM ' . $t); } catch (Throwable $e) {}
}
try { $db->exec("DELETE FROM commitments WHERE source_kind = 'circle'"); } catch (Throwable $e) {}
try { $db->exec('DELETE FROM member_profiles WHERE user_id BETWEEN 800 AND 899'); } catch (Throwable $e) {}
MemberVerification::state(1);
$dom = defined('AV_ORG_DOMAIN') ? AV_ORG_DOMAIN : 'afrovanguard.org.ng';
$user = function (int $id, string $name, string $level, string $role = 'member') use ($db, $dom): int {
    $db->prepare("INSERT INTO lms_users (id,name,email,password_hash,role,created_at) VALUES (?,?,?,?,?,?)")
       ->execute([$id, $name, 'j' . $id . '@' . $dom, 'x', $role, gmdate('Y-m-d H:i:s', time() - 86400)]);
    Levels::set($id, $level, 'test');
    return $id;
};
$lead = function (int $id, string $name) use ($db, $user): int {
    $user($id, $name, 'B', 'mentor');
    Mentorship::becomeMentor($id, ['headline' => 'Lead', 'focus' => '', 'bio' => '', 'capacity' => 10, 'accepting' => true]);
    $db->prepare("UPDATE mentor_profiles SET approval = 'approved' WHERE user_id = ?")->execute([$id]);
    return $id;
};
$L1 = $lead(800, 'Journal Lead One');
$L2 = $lead(801, 'Journal Lead Two');
$c1 = (int) Circles::open($L1, ['name' => 'J Circle One', 'level' => 'A'])['id'];
$c2 = (int) Circles::open($L2, ['name' => 'J Circle Two', 'level' => 'A'])['id'];
$m1 = $user(810, 'Ada Member', 'A');
$m2 = $user(811, 'Bola Member', 'A');
$loner = $user(812, 'No Circle Yet', 'A');
Circles::staffPlace($m1, $c1, 'test');
Circles::staffPlace($m2, $c1, 'test');

/* ── territories ────────────────────────────────────────────────────────── */
ck('territories: the framework\'s ten', count(InfluenceJournal::TERRITORIES) === 10 && isset(InfluenceJournal::TERRITORIES['africa'], InfluenceJournal::TERRITORIES['self']));
ck('territories: an unknown one is refused, and nothing is saved', !InfluenceJournal::setTerritories($m1, ['family', 'mars'])['ok'] && InfluenceJournal::territoriesOf($m1) === []);
$t = InfluenceJournal::setTerritories($m1, ['Community', 'family', 'family']);
ck('territories: saved, de-duplicated, in the framework\'s order', !empty($t['ok']) && $t['territories'] === ['family', 'community']);
ck('territories: saving again replaces the set', InfluenceJournal::setTerritories($m1, ['family', 'school', 'community'])['territories'] === ['family', 'school', 'community']);

/* ── commitments carry a territory ──────────────────────────────────────── */
$csId = (int) CircleSessions::schedule($L1, $c1, ['when' => gmdate('Y-m-d H:i', time() + 3600), 'tz' => 'UTC'])['id'];
$db->prepare('UPDATE circle_sessions SET scheduled_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 7200), $csId]);
$cm = CircleSessions::commit($L1, $csId, $m1, 'Talk to my street about the drainage levy', 'community');
ck('commit: the Lead records a commitment with a territory', !empty($cm['ok']) && (Commitments::get((int) $cm['id'])['territory'] ?? '') === 'community');
ck('commit: a territory the member did not pick is refused', !CircleSessions::commit($L1, $csId, $m1, 'Talk to my street about the drainage levy', 'business')['ok']);
// Review finding 5: a refused territory saves nothing (it used to save the commitment and report a failure).
$csId2 = (int) CircleSessions::schedule($L1, $c1, ['when' => gmdate('Y-m-d H:i', time() + 7200), 'tz' => 'UTC'])['id'];
$db->prepare('UPDATE circle_sessions SET scheduled_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 3600), $csId2]);
ck('commit: a refused territory leaves no commitment behind', !CircleSessions::commit($L1, $csId2, $m1, 'Ask the market chairman about the levy', 'business')['ok']
    && (int) $db->query("SELECT COUNT(*) FROM commitments WHERE source_kind = 'circle' AND source_id = $csId2 AND member_id = $m1")->fetchColumn() === 0);
$cm2 = CircleSessions::commit($m2, $csId, $m2, 'Help my brother with his maths homework', 'family');
ck('commit: a member who picked none may use any territory', !empty($cm2['ok']) && Commitments::get((int) $cm2['id'])['territory'] === 'family');
ck('tag: the member retags their own commitment', !empty(InfluenceJournal::tagCommitment($m1, (int) $cm['id'], 'school')['ok']));
ck('tag: their Lead may too', !empty(InfluenceJournal::tagCommitment($L1, (int) $cm['id'], 'family')['ok']));
ck('tag: another member may not', !InfluenceJournal::tagCommitment($m2, (int) $cm['id'], 'school')['ok']);
ck('tag: another Lead may not', !InfluenceJournal::tagCommitment($L2, (int) $cm['id'], 'school')['ok']);
ck('tag: an unknown territory is refused', !InfluenceJournal::tagCommitment($m1, (int) $cm['id'], 'moon')['ok']);
ck('tag: clearing it is allowed', !empty(InfluenceJournal::tagCommitment($m1, (int) $cm['id'], '')['ok']) && Commitments::get((int) $cm['id'])['territory'] === '');
InfluenceJournal::tagCommitment($m1, (int) $cm['id'], 'community');

/* ── writing ────────────────────────────────────────────────────────────── */
ck('write: too short is refused', !InfluenceJournal::write($m1, ['body' => 'short'])['ok']);
ck('write: too long is refused', !InfluenceJournal::write($m1, ['body' => str_repeat('a', InfluenceJournal::MAX_BODY + 1)])['ok']);
ck('write: an unknown kind is refused', !InfluenceJournal::write($m1, ['body' => 'A fine entry here', 'kind' => 'public'])['ok']);
ck('write: a territory the member did not pick is refused', !InfluenceJournal::write($m1, ['body' => 'A fine entry here', 'territory' => 'africa'])['ok']);
ck('write: someone else\'s commitment cannot be linked', !InfluenceJournal::write($m1, ['body' => 'A fine entry here', 'commitment_id' => (int) $cm2['id']])['ok']);
ck('write: shareable without consent is refused', !InfluenceJournal::write($m1, ['body' => 'A story worth telling', 'kind' => 'shareable'])['ok']);
ck('write: someone with no circle cannot share with a Lead', !InfluenceJournal::write($loner, ['body' => 'Hello there journal', 'kind' => 'lead'])['ok']);
ck('write: someone with no circle can still write privately', !empty(InfluenceJournal::write($loner, ['body' => 'Hello there journal'])['ok']));
$p  = InfluenceJournal::write($m1, ['body' => 'PRIVATE-SECRET I was scared to speak', 'territory' => 'family']);
$l  = InfluenceJournal::write($m1, ['body' => 'LEAD-NOTE I spoke at the meeting', 'kind' => 'lead', 'territory' => 'community', 'commitment_id' => (int) $cm['id']]);
$s  = InfluenceJournal::write($m1, ['body' => 'STORY-ONE we cleared the drain together', 'kind' => 'shareable', 'consent' => true, 'territory' => 'community']);
ck('write: private, lead and shareable entries are saved', !empty($p['ok']) && !empty($l['ok']) && !empty($s['ok']));
ck('write: the default kind is private', InfluenceJournal::mine($m1)[2]['kind'] === 'private');

/* ── who sees what ──────────────────────────────────────────────────────── */
$mine = InfluenceJournal::mine($m1);
ck('mine: the author sees all three, newest first', count($mine) === 3 && $mine[0]['id'] === $s['id']);
ck('mine: filtered by territory', count(InfluenceJournal::mine($m1, 'community')) === 2);
ck('mine: the linked commitment is named', InfluenceJournal::mine($m1, 'community')[1]['commitment'] === 'Talk to my street about the drainage levy');
$asLead = InfluenceJournal::forLead($L1, $m1);
ck('lead: sees the lead and shareable entries', is_array($asLead) && count($asLead) === 2);
ck('lead: never the private one', !str_contains(json_encode($asLead), 'PRIVATE-SECRET'));
ck('lead: another Lead sees nothing', InfluenceJournal::forLead($L2, $m1) === null);
ck('lead: another member sees nothing', InfluenceJournal::forLead($m2, $m1) === null);
ck('lead: a member cannot read their own through the Lead view', InfluenceJournal::forLead($m1, $m1) === null);
ck('lead: shared counts per member', InfluenceJournal::sharedCounts($L1) === [$m1 => 2]);
$stories = InfluenceJournal::stories();
ck('staff: see the shareable story with its author', count($stories) === 1 && $stories[0]['author'] === 'Ada Member' && str_contains($stories[0]['body'], 'STORY-ONE'));
ck('staff: never the private or lead-only entries', !str_contains(json_encode($stories), 'PRIVATE-SECRET') && !str_contains(json_encode($stories), 'LEAD-NOTE'));

/* ── editing and consent ────────────────────────────────────────────────── */
ck('edit: only the author', !InfluenceJournal::update($L1, (int) $l['id'], ['body' => 'Rewritten by the Lead'])['ok']);
ck('edit: the author edits the body', !empty(InfluenceJournal::update($m1, (int) $s['id'], ['body' => 'STORY-ONE we cleared the drain, all twelve of us'])['ok']));
ck('edit: an edit keeps the story\'s consent', count(InfluenceJournal::stories()) === 1);
ck('edit: moving to shareable needs consent', !InfluenceJournal::update($m1, (int) $l['id'], ['kind' => 'shareable'])['ok']);
ck('edit: with consent it becomes a story', !empty(InfluenceJournal::update($m1, (int) $l['id'], ['kind' => 'shareable', 'consent' => true])['ok']) && count(InfluenceJournal::stories()) === 2);
ck('consent: changing the kind withdraws it', !empty(InfluenceJournal::update($m1, (int) $s['id'], ['kind' => 'lead'])['ok']) && count(InfluenceJournal::stories()) === 1);
$row = $db->query('SELECT consent_at FROM influence_journal WHERE id = ' . (int) $s['id'])->fetchColumn();
ck('consent: the record of it is cleared', $row === '');
ck('consent: making it private hides it from the Lead too', !empty(InfluenceJournal::update($m1, (int) $s['id'], ['kind' => 'private'])['ok']) && count(InfluenceJournal::forLead($L1, $m1)) === 1);
ck('edit: an unknown territory is refused on edit', !InfluenceJournal::update($m1, (int) $p['id'], ['territory' => 'moon'])['ok']);

/* ── a new Lead does not inherit ────────────────────────────────────────── */
Circles::staffMove($m1, $c2, 'Better fit for evening meetings', 'test');
ck('move: the old Lead no longer reads the member\'s journal', InfluenceJournal::forLead($L1, $m1) === null);
ck('move: the new Lead does not inherit entries written for the old one', InfluenceJournal::forLead($L2, $m1) === []);
ck('move: the old Lead\'s counts drop the member', InfluenceJournal::sharedCounts($L1) === []);
$n = InfluenceJournal::write($m1, ['body' => 'NEW-LEAD first week in the new circle', 'kind' => 'lead']);
ck('move: a new entry for the new Lead is theirs to read', !empty($n['ok']) && count(InfluenceJournal::forLead($L2, $m1)) === 1);
ck('move: re-sharing an old entry names the new Lead', !empty(InfluenceJournal::update($m1, (int) $s['id'], ['kind' => 'lead'])['ok']) && count(InfluenceJournal::forLead($L2, $m1)) === 2);

/* ── deleting and the summary ───────────────────────────────────────────── */
ck('delete: only the author', !InfluenceJournal::delete($L2, (int) $n['id'])['ok']);
ck('delete: the author deletes for good', !empty(InfluenceJournal::delete($m1, (int) $n['id'])['ok']) && (int) $db->query('SELECT COUNT(*) FROM influence_journal WHERE id = ' . (int) $n['id'])->fetchColumn() === 0);
Commitments::complete((int) $cm['id'], $m1);
$sum = InfluenceJournal::summary($m1);
ck('summary: one row per territory the member picked, none for the rest', array_keys($sum) === ['family', 'school', 'community']);
ck('summary: counts kept commitments and entries', $sum['community']['done'] === 1 && $sum['community']['entries'] === 2 && $sum['family']['entries'] === 1 && $sum['school']['entries'] === 0);
