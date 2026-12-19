<?php
/**
 * tests/enforcement27.test.php — management audit, batch L1: one person
 * cannot do lasting harm.
 *
 *   • A Super Admin could remove themselves or the last Super Admin; one
 *     person made or removed Super Admins; every grant was recorded as "token".
 *   • Any admin set the usual NGV fine amounts (₦0–₦10M) that every import
 *     charges, and the audit line had no amounts.
 *   • Any admin, alone, paused, completed, re-planned or re-dated an NGV
 *     participant — moves that stop fees or write off the programme fee.
 *   • The admin token wrote money and member records as nobody.
 *
 * Behaviour, plus route checks. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e27 = Database::pdo();
AdminRoles::ensure(); Approvals::ensure();
$dom = AdminRoles::domain();
$saved27 = $e27->query('SELECT email, role, caps, added_by, created_at FROM admin_users')->fetchAll(PDO::FETCH_ASSOC);
$e27->exec('DELETE FROM admin_users');
$A = 'ada27@' . $dom; $B = 'bola27@' . $dom; $C = 'chidi27@' . $dom; $D = 'dayo27@' . $dom;
AdminRoles::add($A, 'superadmin', 'seed');
AdminRoles::add($D, 'admin', 'seed');
$run = static fn(string $op, array $args, string $actor, array $ctx): array => Approvals::runHeld($op, $args, $actor, $ctx);

/* ── The admin team ─────────────────────────────────────────────────── */
ck('L1 P27: nobody changes their own role', (AdminRoles::grant($A, 'admin', $A)['code'] ?? '') === 'own_account');
ck('L1 P27: nobody removes themselves', (AdminRoles::revoke($A, $A)['code'] ?? '') === 'own_account');
ck('L1 P27: the last Super Admin cannot be removed, by any door', (AdminRoles::revoke($A, $D)['code'] ?? '') === 'last_superadmin' && (AdminRoles::remove($A)['code'] ?? '') === 'last_superadmin'
   && AdminRoles::roleForEmail($A) === 'superadmin');
ck('L1 P27: …nor demoted', (AdminRoles::grant($A, 'admin', $D)['code'] ?? '') === 'last_superadmin');
$g = AdminRoles::grant($B, 'superadmin', $A);
ck('L1 P27: with no second Super Admin to ask, the second one is made at once, and it says so', !empty($g['ok']) && !empty($g['note']) && AdminRoles::roleForEmail($B) === 'superadmin');
$st = $e27->prepare('SELECT added_by FROM admin_users WHERE email = ?'); $st->execute([$B]);
ck('L1 P27: who granted it is recorded, not "token"', (string) $st->fetchColumn() === $A);
$h = AdminRoles::grant($C, 'superadmin', $A);
ck('L1 P27: from then on, making a Super Admin waits for another Super Admin', !empty($h['held']) && AdminRoles::roleForEmail($C) === '');
$id = (int) $h['approval_id'];
ck('L1 P27: …not the one who asked', (Approvals::decide($id, 'approve', '', $A, $run)['code'] ?? '') === 'own_request');
ck('L1 P27: …not an admin', (Approvals::decide($id, 'approve', '', $D, $run)['code'] ?? '') === 'superadmin_only');
ck('L1 P27: …not the admin token', (Approvals::decide($id, 'approve', '', 'superadmin (token)', $run)['code'] ?? '') === 'named_person');
$ok = Approvals::decide($id, 'approve', '', $B, $run);
ck('L1 P27: …another Super Admin approves, and it happens', ($ok['status'] ?? '') === 'approved' && AdminRoles::roleForEmail($C) === 'superadmin');
$r = AdminRoles::revoke($C, $A);
ck('L1 P27: removing a Super Admin also waits for another', !empty($r['held']) && AdminRoles::roleForEmail($C) === 'superadmin');
Approvals::decide((int) $r['approval_id'], 'approve', '', $B, $run);
ck('L1 P27: …and happens once approved', AdminRoles::roleForEmail($C) === '');
$list = Approvals::list('pending', $D)['approvals'];
$h2 = AdminRoles::grant($C, 'superadmin', $A);
$mine = array_values(array_filter(Approvals::list('pending', $D)['approvals'], static fn($x) => (int) $x['id'] === (int) $h2['approval_id']));
ck('L1 P27: an admin sees a Super Admin request but cannot decide it', $mine && empty($mine[0]['can_decide']));
Approvals::withdraw((int) $h2['approval_id'], $A);
ck('L1 P27: an ordinary role is still one Super Admin\'s call', !empty(AdminRoles::grant('edna27@' . $dom, 'editor', $A)['ok']));

/* ── The fine catalogue ─────────────────────────────────────────────── */
$late = (int) NgvFines::catalogue()['late']['amount'];
$low = NgvFines::saveCatalogue(['late' => max(0, $late - 100)], $A);
ck('L1 P27: lowering a fine applies at once', !empty($low['ok']) && (int) NgvFines::catalogue()['late']['amount'] === max(0, $late - 100));
$aud = (string) $e27->query("SELECT detail FROM lms_audit WHERE action = 'ngv_fine_catalogue' ORDER BY id DESC LIMIT 1")->fetchColumn();
ck('L1 P27: …and the audit says old → new', str_contains($aud, '→') && str_contains($aud, '₦' . number_format($late)));
$base = (int) NgvFines::catalogue()['late']['amount'];
$small = NgvFines::saveCatalogue(['late' => $base + 1000], $A);
ck('L1 P27: a small raise applies at once', !empty($small['ok']) && (int) NgvFines::catalogue()['late']['amount'] === $base + 1000);
$big = NgvFines::saveCatalogue(['late' => $base + 1000 + NgvFines::CATALOGUE_HOLD_RAISE + 1], $A);
ck('L1 P27: a large raise waits for a second Super Admin', !empty($big['held']) && (int) NgvFines::catalogue()['late']['amount'] === $base + 1000);
Approvals::decide((int) $big['approval_id'], 'approve', '', $B, $run);
ck('L1 P27: …and applies when approved', (int) NgvFines::catalogue()['late']['amount'] === $base + 1001 + NgvFines::CATALOGUE_HOLD_RAISE);
NgvFines::saveCatalogue(['late' => $late]);
$fines = (string) file_get_contents(AV_ROOT . '/academy/ngv/fines.php');
ck('L1 P27: only a Super Admin changes the usual amounts', str_contains($fines, "if (\$role !== 'superadmin') json_out(['ok' => false, 'code' => 'superadmin_only'"));

/* ── NGV enrolment money changes ────────────────────────────────────── */
$e27->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')->execute(['Enrol TwentySeven', 'enrol27@p27.test', 'x', 'member', 'active']);
$m = (int) $e27->lastInsertId();
NgvMember::ensureParticipant($m, ['name' => 'Enrol TwentySeven', 'email' => 'enrol27@p27.test']);
NgvMember::setAdmin($m, ['status' => 'active', 'start_date' => '2026-01-05']);
ck('L1 P27: a pause, a completion, a new end date or start date are money changes',
   NgvMember::moneyFields($m, ['status' => 'paused']) === ['status' => 'paused'] && NgvMember::moneyFields($m, ['status' => 'completed']) === ['status' => 'completed']
   && NgvMember::moneyFields($m, ['end_date' => '2026-06-30']) === ['end_date' => '2026-06-30'] && NgvMember::moneyFields($m, ['start_date' => '2026-02-01']) === ['start_date' => '2026-02-01']);
ck('L1 P27: …staying active, the same date, or the cohort are not',
   NgvMember::moneyFields($m, ['status' => 'active', 'start_date' => '2026-01-05', 'cohort' => 'B']) === []);
$hid = Approvals::hold('ngv_enrolment', ['member_id' => $m, 'patch' => ['status' => 'paused']], NgvMember::describeMoneyPatch($m, ['status' => 'paused']), $D, 'admin', 0, '');
ck('L1 P27: a held enrolment change says what it was and what it will be', str_contains((string) $hid['summary'], 'active → paused') && (string) NgvMember::participant($m)['status'] === 'active');
$selfRun = Approvals::runHeld('ngv_enrolment', ['member_id' => $m, 'patch' => ['status' => 'paused']], $D . ' (approved by enrol27@p27.test)', []);
ck('L1 P27: nobody approves a change to their own enrolment', ($selfRun['code'] ?? '') === 'own_account' && (string) NgvMember::participant($m)['status'] === 'active');
Approvals::decide((int) $hid['approval_id'], 'approve', '', $A, $run);
ck('L1 P27: another admin approves, and it applies', (string) NgvMember::participant($m)['status'] === 'paused');
$members = (string) file_get_contents(AV_ROOT . '/academy/ngv/members.php');
ck('L1 P27: the member desk holds money fields and saves the rest', str_contains($members, '$moneyPatch = NgvMember::moneyFields($mid, $patch);') && str_contains($members, "Approvals::hold('ngv_enrolment'"));

/* ── The admin token is not a person ────────────────────────────────── */
$pages = ['attendance', 'books', 'courses', 'desk', 'fines', 'reading-review', 'members'];
$missing = array_filter($pages, static fn($p) => !str_contains((string) file_get_contents(AV_ROOT . '/academy/ngv/' . $p . '.php'), "require_same_origin();\n    av_named_staff_required();"));
ck('L1 P27: every NGV staff write needs a named person', !$missing);
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
$gate = substr($api, (int) strpos($api, 'Money and member records are changed by a named person'), 600);
ck('L1 P27: …and so do Studio money and member writes', str_contains($gate, 'in_array($action, $moneyOnly, true)') && str_contains($gate, 'roster_|mem_|membership_|dues_') && str_contains($gate, 'av_named_staff_required();'));

/* ── Put the team back ──────────────────────────────────────────────── */
$e27->exec('DELETE FROM admin_users');
$ins = $e27->prepare('INSERT INTO admin_users (email, role, caps, added_by, created_at) VALUES (?, ?, ?, ?, ?)');
foreach ($saved27 as $row) $ins->execute([$row['email'], $row['role'], $row['caps'] ?? '', $row['added_by'] ?? '', $row['created_at'] ?? '']);
