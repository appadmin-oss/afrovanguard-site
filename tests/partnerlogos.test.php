<?php
/**
 * tests/partnerlogos.test.php — partner logos (lib/PartnerLogos.php, ADR 0082).
 *
 *   one logo per organisation: set once, shown on every record it partners, matched
 *     case- and punctuation-blind
 *   refusals: nobody on a project with the partner; only an image this site serves; a
 *     name no project lists
 *   remove: back to initials; every change audited
 *   the wiring: the Studio action is management-only, POST; the record shows the image
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$pdo = Database::pdo();
WorkProjects::ensure();
ProjectActivity::ensure();
PublicProjects::ensure();
PartnerLogos::ensure();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
$sfx = bin2hex(random_bytes(4));
$mk = static function (string $who) use ($pdo, $sfx): array {
    $email = strtolower($who) . ".pl.$sfx@example.org";
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, role, created_at) VALUES (?,?,'','active','member',?)")->execute(["$who $sfx", $email, gmdate('Y-m-d H:i:s')]);
    return ['id' => (int) $pdo->lastInsertId(), 'email' => $email];
};
$lead = $mk('Lead'); $staff = $mk('Staff');
$org = "Acme Media $sfx";
$p1 = (int) WorkProjects::create($pdo, $lead['id'], ['title' => "Fair one $sfx", 'summary' => 'Short.', 'kind' => 'collaborative'])['id'];
$p2 = (int) WorkProjects::create($pdo, $lead['id'], ['title' => "Fair two $sfx", 'summary' => 'Short.', 'kind' => 'collaborative'])['id'];
ProjectActivity::savePartner($pdo, $p1, $lead['id'], ['name' => $org, 'kind' => 'company', 'contribution' => 'Media partner']);
ProjectActivity::savePartner($pdo, $p2, $lead['id'], ['name' => strtoupper($org) . '.', 'kind' => 'company', 'contribution' => '']);
$img = '/uploads/logo-' . $sfx . '.png';

ck('logo: none yet, so the record shows initials', PartnerLogos::url($org) === '');
ck('refuse: someone on a project with the partner', PartnerLogos::set($pdo, $org, $img, $lead['id'], 'lead')['code'] === 'own_record' && PartnerLogos::url($org) === '');
ck('refuse: not an image', PartnerLogos::set($pdo, $org, '/uploads/notes.pdf', $staff['id'], 'staff')['code'] === 'invalid');
ck('refuse: an image from another site', PartnerLogos::set($pdo, $org, 'https://evil.example/logo.png', $staff['id'], 'staff')['code'] === 'invalid');
ck('refuse: a script address', PartnerLogos::set($pdo, $org, 'javascript:alert(1)//.png', $staff['id'], 'staff')['code'] === 'invalid');
ck('refuse: a name no project lists', PartnerLogos::set($pdo, "Nobody $sfx", $img, $staff['id'], 'staff')['code'] === 'not_found');

$r = PartnerLogos::set($pdo, $org, $img, $staff['id'], 'staff@example.org');
ck('set: staff not on the projects set it', $r['ok'] && PartnerLogos::url($org) === $img);
ck('set: the same organisation, written differently, shares it', PartnerLogos::url(strtoupper($org) . '.') === $img);
$tok = PartnerLogos::set($pdo, $org, $img, 0, 'superadmin (token)');
ck('set: the admin token may set it', $tok['ok']);
$pdo->prepare("UPDATE work_project_public SET state = 'published' WHERE project_id IN (?, ?)")->execute([$p1, $p2]);
$pdo->prepare("INSERT INTO work_project_public (project_id, state, asked_by, asked_at) SELECT ?, 'published', 0, ? WHERE NOT EXISTS (SELECT 1 FROM work_project_public WHERE project_id = ?)")->execute([$p1, gmdate('Y-m-d H:i:s'), $p1]);
$rec = PublicProjects::record($pdo, $p1);
ck('show: the public record carries the logo', ($rec['partners'][0]['logo'] ?? '') === $img);
ck('show: the Studio review carries it', (ProjectReview::view($pdo, $p2, $staff['id'])['project']['partners'][0]['logo'] ?? '') === $img);
$aud = (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'partner_logo_set' AND target = " . $pdo->quote($org))->fetchColumn();
ck('audit: each set is in the audit trail', $aud >= 2);

ck('remove: refused to someone on the project too', PartnerLogos::set($pdo, $org, '', $lead['id'], 'lead')['code'] === 'own_record' && PartnerLogos::url($org) === $img);
ck('remove: back to initials', PartnerLogos::set($pdo, $org, '', $staff['id'], 'staff')['ok'] && PartnerLogos::url($org) === '');
ck('remove: audited', (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'partner_logo_remove' AND target = " . $pdo->quote($org))->fetchColumn() === 1);

ck('bundled: every shipped logo exists and is an image', (static function (): bool {
    foreach (PartnerLogos::BUNDLED as $k => $path) if (!is_file(AV_ROOT . $path) || PartnerLogos::clean($path) === '' || $k !== PartnerLogos::key($k)) return false;
    return true;
})());

$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('wiring: management-only', (bool) preg_match("/'project_staff_evidence', 'partner_logo_set'/", $api));
ck('wiring: POST only', (bool) preg_match("/case 'partner_logo_set':\\s*if \\(\\\$method !== 'POST'\\)/", $api));
$rec = (string) file_get_contents(AV_ROOT . '/projects/record.php');
ck('wiring: the record shows the image instead of initials', str_contains($rec, 'class="pc-logo"'));
ck('wiring: the Studio offers Add logo / Change logo / Remove logo', str_contains((string) file_get_contents(AV_ROOT . '/admin/app.js'), "'Change logo' : 'Add logo'"));
