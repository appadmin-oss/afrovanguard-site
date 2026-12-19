<?php
/**
 * tests/enforcement15.test.php — fairness audit, batch B.
 *
 *   • Revoking a certificate took it away at once, with no notice to the
 *     holder and no appeal. It is now a case: the holder is told and can
 *     answer, somebody else confirms it, and an appeal can restore it.
 *   • A demotion on NGG withdrew the member here on NGG's word alone, which
 *     voids their card and can make the programme fee due. It now raises a
 *     withdrawal case; promoted again before then, the case is dropped.
 *
 * Behaviour only. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e15 = Database::pdo();
Sanctions::ensure(); Conduct::ensure(); NgvIntake::ensure();
$e15User = static function (string $name) use ($e15): int {
    $e15->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, 'u' . bin2hex(random_bytes(4)) . '@p15.test', 'x', 'member', 'active']);
    return (int) $e15->lastInsertId();
};
$e15Told = static function (int $id, string $like) use ($e15): bool {
    $st = $e15->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE ?');
    $st->execute([$id, $like]);
    return (int) $st->fetchColumn() > 0;
};
$desk = $e15User('Desk Fifteen');
$cm = $e15User('Committee Fifteen');
$e15->prepare(Database::insertIgnore('compliance_members', ['user_id', 'added_by', 'created_at']))->execute([$cm, 'test', gmdate('Y-m-d H:i:s')]);
$by = ['id' => $cm, 'email' => 'cm@p15.test'];
$later = static function (): void { Sanctions::$nowForTests = time() + (Sanctions::noticeDays() + 1) * 86400; };

/* ── A certificate is revoked only when a case is confirmed ──────────── */
$holder = $e15User('Holder Fifteen');
NgvMember::ensureParticipant($holder, ['name' => 'Holder Fifteen', 'email' => 'holder@p15.test']);
NgvMember::addCertification($holder, ['title' => 'Spreadsheets Level 2', 'issued_by' => 'Afrovanguard', 'issued_on' => '2026-09-01']);
$cert = NgvMember::certifications($holder)[0];
$verify = static fn() => NgvMember::certForVerify((int) $cert['id'], (string) $cert['code']);

$r = NgvMember::revokeCertification((int) $cert['id'], 'The assessment was sat by somebody else.', $desk);
$case = Sanctions::get((int) ($r['case_id'] ?? 0));
ck('enforcement P15: revoking a certificate raises a case', !empty($r['proposed']) && $case && $case['kind'] === 'cert_revocation' && $case['status'] === 'proposed');
ck('enforcement P15: …the certificate still verifies meanwhile', $verify()['revoked'] === false);
ck('enforcement P15: …and the holder is told and can answer', $e15Told($holder, 'Something has been raised about you%'));
ck('enforcement P15: a second proposal while one waits is refused', empty(NgvMember::revokeCertification((int) $cert['id'], 'The assessment was sat by somebody else.', $desk)['ok']));
ck('enforcement P15: the person who proposed it cannot confirm it', empty(Sanctions::decide((int) $case['id'], ['id' => $desk, 'email' => 'd@p15.test'], 'confirm', 'Agreed.')['ok']));
$later();
ck('enforcement P15: somebody else confirms it', !empty(Sanctions::decide((int) $case['id'], $by, 'confirm', 'The invigilator saw the swap.')['ok']));
ck('enforcement P15: …and only then is it revoked, with the reason given', $verify()['revoked'] === true && $verify()['revokeReason'] === 'The assessment was sat by somebody else.');
ck('enforcement P15: the holder may appeal', !empty(Sanctions::appeal($holder, (int) $case['id'], 'I sat it myself; the invigilator confused me with my twin.')['ok']));
$judge = $e15User('Judge Fifteen');
$e15->prepare(Database::insertIgnore('compliance_members', ['user_id', 'added_by', 'created_at']))->execute([$judge, 'test', gmdate('Y-m-d H:i:s')]);
$h = Sanctions::hear((int) $case['id'], ['id' => $judge, 'email' => 'j@p15.test'], 'overturned', 'The register shows the twin was elsewhere.');
ck('enforcement P15: overturned on appeal, the certificate verifies again', !empty($h['ok']) && $verify()['revoked'] === false);
$rejCert = (function () use ($holder, $desk, $by, $later) {
    NgvMember::addCertification($holder, ['title' => 'Typing Level 1', 'issued_by' => 'Afrovanguard', 'issued_on' => '2026-09-02']);
    $c = array_values(array_filter(NgvMember::certifications($holder), static fn($x) => $x['title'] === 'Typing Level 1'))[0];
    $r = NgvMember::revokeCertification((int) $c['id'], 'Probably issued twice by mistake.', $desk);
    Sanctions::decide((int) $r['case_id'], $by, 'reject', 'It was not issued twice.');
    return NgvMember::certForVerify((int) $c['id'], (string) $c['code'])['revoked'] === false;
})();
ck('enforcement P15: rejected, it is never revoked', $rejCert);
Sanctions::$nowForTests = null;

/* ── NGG's demotion is a case, not a withdrawal ──────────────────────── */
$ngg = $e15User('Ngg Fifteen');
NgvMember::ensureParticipant($ngg, ['name' => 'Ngg Fifteen', 'email' => 'ngg15@p15.test']);
$nggId = 'NGG-P15-' . bin2hex(random_bytes(3));
$e15->prepare("INSERT INTO ngv_intake (delivery_id, ngg_member_id, name, email, status, member_id, received_at, updated_at) VALUES (?,?,?,?,?,?,?,?)")
    ->execute(['d-' . $nggId, $nggId, 'Ngg Fifteen', 'ngg15@p15.test', 'linked', $ngg, gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);
$rv = NgvIntake::revoke(['nggMemberId' => $nggId]);
$nc = Sanctions::get((int) ($rv['case_id'] ?? 0));
ck('enforcement P15: a demotion on NGG raises a withdrawal case', $nc && $nc['kind'] === 'withdrawal' && $nc['status'] === 'proposed' && (int) $nc['subject_id'] === $ngg);
ck('enforcement P15: …and withdraws nobody yet', (string) NgvMember::participant($ngg)['status'] === 'active');
ck('enforcement P15: …the member is told', $e15Told($ngg, 'Something has been raised about you%'));
ck('enforcement P15: the same demotion again raises no second case', (int) (NgvIntake::revoke(['nggMemberId' => $nggId])['case_id'] ?? -1) === (int) $nc['id']
   || count(array_filter(Sanctions::forMember($ngg), static fn($c) => $c['kind'] === 'withdrawal')) === 1);
$back = NgvIntake::take(['nggMemberId' => $nggId, 'name' => 'Ngg Fifteen', 'email' => 'ngg15@p15.test']);
ck('enforcement P15: promoted again before a decision, the case is dropped', ($back['status'] ?? '') === 'restored' && Sanctions::get((int) $nc['id'])['status'] === 'withdrawn');
ck('enforcement P15: …and they stayed on the programme throughout', (string) NgvMember::participant($ngg)['status'] === 'active');
