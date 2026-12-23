<?php
/**
 * tests/enforcement5.test.php — docs/enforcement.md, phase 5: promotion and guardians.
 *
 *   • One committee member could promote anybody, on their own say-so, with
 *     nothing written down.
 *   • A member with an open integrity finding could be promoted.
 *   • A level changed at the member desk ran at once for a Super Admin.
 *   • A child's fine, damage charge or sanction was told to the child alone.
 *
 * Behaviour only. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e5 = Database::pdo();
Conduct::ensure(); Levels::ensure(); Mentorship::ensure(); QuestDesk::ensurePromotions(); Approvals::ensure();
Sanctions::ensure(); MemberRoster::ensure();
Sanctions::$nowForTests = null;
$e5->exec('DELETE FROM quest_promotion_recs');
$e5->exec('DELETE FROM compliance_members');
$e5->exec('DELETE FROM av_approvals');

$e5User = static function (string $name, string $role = 'member') use ($e5): int {
    $e5->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, strtolower(str_replace(' ', '.', $name)) . '.' . bin2hex(random_bytes(3)) . '@p5.test', 'x', $role, 'active']);
    return (int) $e5->lastInsertId();
};
$e5Committee = static function (int $id) use ($e5): array {
    $e5->prepare(Database::insertIgnore('compliance_members', ['user_id', 'added_by', 'created_at']))->execute([$id, 'test', gmdate('Y-m-d H:i:s')]);
    return ['id' => $id, 'email' => 'c' . $id . '@p5.test'];
};

$evidence   = 'Led the reading circle for eight weeks and mentored two newer members.';
$assessment = 'Met them and checked the work against the level A outcomes.';

/* ── Promotion takes two people and a written reason ───────────────────── */
$m1 = $e5User('Promo Member');
Levels::set($m1, 'O', 'test');
$c1 = $e5Committee($e5User('Promo One'));
$c2 = $e5Committee($e5User('Promo Two'));

ck('enforcement P5: nobody is promoted without a recommendation', !QuestDesk::promote($m1, 'A', $c1, $assessment)['ok'] && Levels::of($m1) === 'O');
ck('enforcement P5: a recommendation needs real evidence', !QuestDesk::recommend($m1, 'A', $c1, 'good')['ok']);
ck('enforcement P5: only the committee recommends', !QuestDesk::recommend($m1, 'A', ['id' => $e5User('Not Committee')], $evidence)['ok']);
ck('enforcement P5: a recommendation is for the next level only', !QuestDesk::recommend($m1, 'B', $c1, $evidence)['ok']);
$rec = QuestDesk::recommend($m1, 'A', $c1, $evidence);
ck('enforcement P5: the committee recommends with evidence, and nothing moves yet', $rec['ok'] && Levels::of($m1) === 'O' && QuestDesk::pendingPromotion($m1) !== null);
ck('enforcement P5: one recommendation at a time', !QuestDesk::recommend($m1, 'A', $c2, $evidence)['ok']);
ck('enforcement P5: whoever recommended cannot also assess', !QuestDesk::promote($m1, 'A', $c1, $assessment)['ok'] && Levels::of($m1) === 'O');
ck('enforcement P5: the assessor writes what they checked', !QuestDesk::promote($m1, 'A', $c2, 'ok')['ok'] && Levels::of($m1) === 'O');
ck('enforcement P5: a second committee member promotes', QuestDesk::promote($m1, 'A', $c2, $assessment)['ok'] && Levels::of($m1) === 'A');
ck('enforcement P5: the recommendation is spent once used', QuestDesk::pendingPromotion($m1) === null && !QuestDesk::promote($m1, 'B', $c2, $assessment)['ok']);
$row = $e5->query('SELECT * FROM quest_promotion_recs WHERE member_id = ' . $m1)->fetch(PDO::FETCH_ASSOC);
ck('enforcement P5: the record keeps both names and both reasons',
   $row && (int) $row['recommended_by'] === $c1['id'] && (int) $row['assessed_by'] === $c2['id']
   && (string) $row['evidence'] === $evidence && (string) $row['assessment'] === $assessment && (string) $row['status'] === 'confirmed');

/* Declined */
$m2 = $e5User('Promo Declined');
Levels::set($m2, 'O', 'test');
QuestDesk::recommend($m2, 'A', $c1, $evidence);
ck('enforcement P5: whoever recommended cannot decline it either', !QuestDesk::declinePromotion($m2, $c1, 'Changed my mind about this one.')['ok'] && QuestDesk::pendingPromotion($m2) !== null);
ck('enforcement P5: a recommendation can be declined, with a note', QuestDesk::declinePromotion($m2, $c2, 'Not yet: attendance this month is below the bar.')['ok']
   && QuestDesk::pendingPromotion($m2) === null && Levels::of($m2) === 'O');

/* Integrity block */
$m3 = $e5User('Promo Flagged');
Levels::set($m3, 'O', 'test');
$f = QuestRecord::raiseFinding($m3, 'resources', 'Took the float from the Saturday session and did not account for it when asked on the Monday.', $c1);
ck('enforcement P5: (an integrity finding is open)', $f['ok'] && !QuestRecord::holdsIntegrity($m3));
ck('enforcement P5: an open integrity finding blocks a recommendation', !QuestDesk::recommend($m3, 'A', $c1, $evidence)['ok']);

/* ── A level change at the desk waits for a second person ─────────────── */
$m4 = $e5User('Desk Level');
Levels::set($m4, 'O', 'test');
$superCtx = ['studio_role' => 'superadmin', 'self_id' => 0];
AdminRoles::add('second' . bin2hex(random_bytes(3)) . '@' . AdminRoles::domain(), 'admin', 'seed');   /* somebody else to approve (ADR 0106) */
$held = Approvals::intercept('roster_update', ['id' => $m4, 'level' => 'B'], $superCtx, 'boss@p5.test');
ck('enforcement P5: a level change waits for approval, even for a Super Admin', is_array($held) && Levels::of($m4) === 'O');
ck('enforcement P5: …and says what it would change', is_array($held) && str_contains(json_encode($held), 'level'));
ck('enforcement P5: a desk save that leaves the level alone is not held',
   Approvals::intercept('roster_update', ['id' => $m4, 'level' => 'O', 'phone' => '08000000000'], $superCtx, 'boss@p5.test') === null);

/* ── Guardians are copied on adverse notices for a child ──────────────── */
$sent = [];
$cap = static function (array $m) use (&$sent): bool { $sent[] = $m; return true; };
$mailWas = getenv('AV_MAIL_DISABLED');
putenv('AV_MAIL_DISABLED=0');
Mailer::fakeRoads(['smtp' => $cap, 'resend' => $cap, 'relay' => $cap, 'host' => $cap]);
$to = static function (string $addr) use (&$sent): int {
    return count(array_filter($sent, static fn($m) => str_contains(strtolower(json_encode($m['to'] ?? '')), strtolower($addr))));
};

$ngv = NgvDb::pdo();
$ngv->exec("DELETE FROM ngv_applications WHERE email LIKE '%@p5kid.test'");
$enrol = static function (int $id, string $email) use ($ngv): void {
    $ngv->prepare("INSERT INTO ngv_participants (member_id, name, email, status, start_date, created_at, updated_at) VALUES (?, ?, ?, 'active', '2026-01-05', '2026-01-05', '2026-01-05')")
        ->execute([$id, 'P' . $id, $email]);
};
$apply = static function (int $id, string $email, string $dob, string $gEmail, bool $confirmed) use ($ngv): void {
    $ngv->prepare("INSERT INTO ngv_applications (name, email, dob, guardian_email, guardian_confirmed_at, member_id, status, created_at) VALUES (?, ?, ?, ?, ?, ?, 'accepted', '2026-01-01')")
        ->execute(['Kid ' . $id, $email, $dob, $gEmail, $confirmed ? '2026-01-02 10:00:00' : '', $id]);
};
$admin = $e5User('Fine Admin', 'admin');
$kidDob = (string) (((int) date('Y')) - 15) . '-03-01';

$kid = $e5User('Child Member');  $enrol($kid, 'kid@p5kid.test');  $apply($kid, 'kid@p5kid.test', $kidDob, 'mum@p5kid.test', true);
$unv = $e5User('Child Unproved'); $enrol($unv, 'unv@p5kid.test'); $apply($unv, 'unv@p5kid.test', $kidDob, 'typed@p5kid.test', false);
$adl = $e5User('Adult Member');  $enrol($adl, 'adl@p5kid.test');  $apply($adl, 'adl@p5kid.test', '1990-03-01', 'parent@p5kid.test', true);

ck('enforcement P5: a child with a confirmed guardian has that address', Guardians::emailsFor($kid) === ['mum@p5kid.test']);
ck('enforcement P5: an address the child only typed is not used', Guardians::emailsFor($unv) === []);
ck('enforcement P5: an adult has no guardian copy', Guardians::emailsFor($adl) === []);

$sent = [];
NgvFines::issue($kid, 'conduct', 1000, 'Phone out during the session', gmdate('Y-m-d'), true, $admin);
ck('enforcement P5: a child\'s fine goes to their guardian too', $to('mum@p5kid.test') === 1);
$sent = [];
NgvFines::issue($unv, 'conduct', 1000, 'Phone out during the session', gmdate('Y-m-d'), true, $admin);
ck('enforcement P5: …but never to an unproved address', $to('typed@p5kid.test') === 0);
$sent = [];
NgvFines::issue($adl, 'conduct', 1000, 'Phone out during the session', gmdate('Y-m-d'), true, $admin);
ck('enforcement P5: …nor to an adult\'s parent', $to('parent@p5kid.test') === 0);

$sent = [];
NgvDamage::report($kid, ['item' => 'Projector', 'description' => 'Knocked off the table during setup.', 'occurred_on' => gmdate('Y-m-d')], $admin, false);
ck('enforcement P5: a child\'s damage report goes to their guardian too', $to('mum@p5kid.test') === 1);

$sent = [];
$w = Sanctions::propose('withdrawal', $kid, 'Did not attend any session for six weeks and did not answer three calls.', $admin);
ck('enforcement P5: a sanction raised about a child is told to their guardian', $w['ok'] && $to('mum@p5kid.test') >= 1);

Mailer::fakeRoads(null);
if ($mailWas === false) putenv('AV_MAIL_DISABLED'); else { putenv('AV_MAIL_DISABLED=' . $mailWas); $_ENV['AV_MAIL_DISABLED'] = $mailWas; }
