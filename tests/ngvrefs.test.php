<?php
/**
 * tests/ngvrefs.test.php — NGV references and a guarantor for everyone (batch N6).
 *
 *   • The form names two referees outside the family, not the applicant, not
 *     the guarantor, not the same person twice.
 *   • They are asked when the applicant is invited, by a private link that
 *     closes after use or 30 days; the cron chases, three emails at most.
 *   • A reference that raises a concern is flagged. Staff can send the link
 *     again (five times at most) or record one given on paper or by phone.
 *   • Every vanguard has a guarantor seen in person. One enrolled without one
 *     is listed, and staff record one at the console; a child's is their
 *     parent or guardian, and is then copied on adverse notices.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);
require_once __DIR__ . '/_ngvdesk.php';

$ck = Database::pdo();
$nv = NgvDb::pdo();
NgvReferees::ensure(); NgvGuarantor::ensure(); MemberRoster::ensure(); Birthdays::ensure();
$nv->exec("DELETE FROM ngv_referees WHERE application_id IN (SELECT id FROM ngv_applications WHERE email LIKE '%@rf.test')");
$nv->exec("DELETE FROM ngv_applications WHERE email LIKE '%@rf.test'");
$nv->exec("DELETE FROM ngv_guarantors WHERE member_id IN (SELECT member_id FROM ngv_participants WHERE email LIKE '%@rf.test')");

$R = static fn(array $over = []): array => $over + [
    'r1_name' => 'Mrs Ada Teacher', 'r1_relationship' => 'my maths teacher', 'r1_org' => 'Kings College', 'r1_email' => 'ada.t@rf.test', 'r1_phone' => '08031112222',
    'r2_name' => 'Pastor Femi Lead', 'r2_relationship' => 'my youth pastor', 'r2_org' => 'Grace Chapel', 'r2_email' => 'femi.p@rf.test', 'r2_phone' => '08033334444',
];
$G = ['g_email' => 'mum@rf.test', 'g_phone' => '08035556666'];

/* ── The form's referees ────────────────────────────────────────────── */
$c = NgvReferees::clean($R(), 'kid@rf.test', '08030000001', $G);
ck('refs: two referees outside the family are accepted', $c['ok'] && count($c['clean']) === 2 && $c['clean'][0]['email'] === 'ada.t@rf.test');
ck('refs: one is not enough', !NgvReferees::clean($R(['r2_name' => '', 'r2_email' => '']), 'kid@rf.test', '', $G)['ok']);
ck('refs: not the applicant, by email or by phone',
   str_contains(NgvReferees::clean($R(['r1_email' => 'KID@rf.test']), 'kid@rf.test', '', $G)['error'], 'other than you')
   && str_contains(NgvReferees::clean($R(['r2_phone' => '+234 803 000 0001']), 'kid@rf.test', '08030000001', $G)['error'], 'other than you'));
ck('refs: not the guarantor, who already vouches for them',
   str_contains(NgvReferees::clean($R(['r1_email' => 'mum@rf.test']), 'kid@rf.test', '', $G)['error'], 'guarantor')
   && str_contains(NgvReferees::clean($R(['r2_phone' => '0803 555 6666']), 'kid@rf.test', '', $G)['error'], 'guarantor'));
ck('refs: not a relative', str_contains(NgvReferees::clean($R(['r1_relationship' => 'My Uncle']), 'kid@rf.test', '', $G)['error'], 'outside your family')
   && NgvReferees::isFamily('older sisters') && !NgvReferees::isFamily('my maths teacher') && !NgvReferees::isFamily('Sonia my boss'));
ck('refs: not the same person twice', str_contains(NgvReferees::clean($R(['r2_email' => 'ada.t@rf.test']), 'kid@rf.test', '', $G)['error'], 'different person'));
ck('refs: a working email and a ten-digit phone', str_contains(NgvReferees::clean($R(['r1_email' => 'nope']), 'kid@rf.test', '', $G)['error'], 'email')
   && str_contains(NgvReferees::clean($R(['r2_phone' => '12345']), 'kid@rf.test', '', $G)['error'], '10 digits'));

/* ── Asked at invitation, by a private link ─────────────────────────── */
$aid = NgvMember::submitApplication(['name' => 'Kemi Applicant', 'email' => 'kemi@rf.test', 'phone' => '08030000009', 'dob' => '2000-01-01',
                                     'g_name' => 'Mum Applicant', 'g_relationship' => 'parent', 'g_phone' => '08035556666', 'g_email' => 'mum@rf.test',
                                     'consent' => true, 'understood' => true, 'source' => 'register']);
NgvReferees::add($aid, $c['clean']);
$rows = NgvReferees::forApp($aid);
ck('refs: named on the form, nobody is emailed yet', count($rows) === 2 && $rows[0]['status'] === 'named' && (int) $rows[0]['requests'] === 0);
NgvReferees::add($aid, $c['clean']);
ck('refs: the form sent again does not double them', count(NgvReferees::forApp($aid)) === 2);
$inv = NgvRegistration::invite($aid, 0);
$rows = NgvReferees::forApp($aid);
ck('refs: inviting the applicant asks both referees', $inv['ok'] && $inv['referees_asked'] === 2 && $rows[0]['status'] === 'requested' && (int) $rows[1]['requests'] === 1 && strlen((string) $rows[0]['token_hash']) === 64);
NgvReferees::add($aid, $c['clean']);
ck('refs: the form sent again after they were asked keeps the asked rows, not a second pair', count(NgvReferees::forApp($aid)) === 2 && NgvReferees::forApp($aid)[0]['status'] === 'requested');
ck('refs: the summary says none are in yet', NgvReferees::summary($rows)['line'] === '0 of 2 references in' && !NgvReferees::summary($rows)['enough']);

$t1 = NgvReferees::request((int) $rows[0]['id'], 'test')['token'];
ck('refs: a new link replaces the old', NgvReferees::byToken($t1) !== null && (int) NgvReferees::get((int) $rows[0]['id'])['requests'] === 2);
ck('refs: a link that is not one is not one', NgvReferees::byToken('abc') === null && NgvReferees::byToken(str_repeat('0', 48)) === null);

/* ── The answers ────────────────────────────────────────────────────── */
$good = ['capacity' => 'teacher', 'known_years' => '3', 'related' => 'no', 'honest' => 'yes',
         'rating' => array_fill_keys(array_keys(NgvReferees::TRAITS), 'good'), 'safeguarding' => 'no', 'disciplinary' => 'no',
         'recommend' => 'strongly', 'signed_name' => 'Ada Teacher', 'signed_phone' => '08031112222', 'declaration' => '1'];
$v = NgvReferees::validateResponse(['rating' => ['conduct' => 'poor']] + $good);
ck('refs: a poor rating needs a reason', !$v['ok'] && isset($v['errors']['ratings_reason']));
ck('refs: a safeguarding "yes" needs the detail', isset(NgvReferees::validateResponse(['safeguarding' => 'yes'] + $good)['errors']['safeguarding']));
ck('refs: unsigned is not sent', isset(NgvReferees::validateResponse(array_diff_key($good, ['declaration' => 1]))['errors']['declaration']));
$bad = NgvReferees::respond($t1, ['recommend' => ''] + $good, '1.2.3.4');
ck('refs: a form with gaps is returned with what is missing, the link still open', !$bad['ok'] && isset($bad['errors']['recommend']) && NgvReferees::byToken($t1) !== null);
$ok = NgvReferees::respond($t1, $good, '1.2.3.4');
$row = NgvReferees::get((int) $rows[0]['id']);
ck('refs: a good reference is received, with no concern, and the link closes', $ok['ok'] && !$ok['concern'] && $row['status'] === 'received' && $row['token_hash'] === '' && NgvReferees::byToken($t1) === null && (int) $row['concern'] === 0);
ck('refs: sending it twice counts once', !NgvReferees::respond($t1, $good)['ok']);
ck('refs: what makes a concern', NgvReferees::concern(['safeguarding' => 'yes']) && NgvReferees::concern(['related' => 'yes']) && NgvReferees::concern(['honest' => 'no'])
   && NgvReferees::concern(['recommend' => 'no']) && NgvReferees::concern(['ratings' => ['conduct' => 'poor']]) && NgvReferees::concern(['disciplinary' => 'yes'])
   && !NgvReferees::concern(['ratings' => ['conduct' => 'below'], 'recommend' => 'reservations']));
$t2 = NgvReferees::request((int) $rows[1]['id'], 'test')['token'];
$r2 = NgvReferees::respond($t2, ['safeguarding' => 'yes', 'safeguarding_detail' => 'Was rough with juniors last term'] + $good);
$sum = NgvReferees::summary(NgvReferees::forApp($aid));
ck('refs: one raising a concern is flagged, and the summary says so', $r2['concern'] && $sum['concern'] && $sum['enough'] && str_contains($sum['line'], 'concern'));
ck('refs: a link expires after 30 days', (function () use ($nv, $aid) {
    $id = NgvReferees::add($aid, [['name' => 'Late Ref', 'relationship' => 'coach', 'organisation' => '', 'email' => 'late@rf.test', 'phone' => '08037778888']])[0];
    $t = NgvReferees::request($id)['token'];
    $nv->prepare('UPDATE ngv_referees SET requested_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 31 * 86400), $id]);
    return NgvReferees::byToken($t) === null;
})());

/* ── Declining, offline, the limit ──────────────────────────────────── */
$did = NgvReferees::add($aid, [['name' => 'Busy Person', 'relationship' => 'employer', 'organisation' => '', 'email' => 'busy@rf.test', 'phone' => '08039990000']])[0];
$td = NgvReferees::request($did)['token'];
ck('refs: a referee may decline, and the link closes', NgvReferees::decline($td, 'Hardly know them')['ok'] && NgvReferees::get($did)['status'] === 'declined' && !NgvReferees::decline($td, '')['ok']);
$oid = NgvReferees::add($aid, [['name' => 'Phone Person', 'relationship' => 'mentor', 'organisation' => '', 'email' => 'phone@rf.test', 'phone' => '08039990001']])[0];
ck('refs: a reference by phone needs how, and what they said', !NgvReferees::recordOffline($oid, 'fax', str_repeat('x', 30), false, 'staff')['ok'] && !NgvReferees::recordOffline($oid, 'phone', 'Fine.', false, 'staff')['ok']);
ck('refs: …and is then recorded, closing the link', NgvReferees::recordOffline($oid, 'phone', 'Known two years through mentoring; recommends them warmly.', false, 'staff')['ok']
   && NgvReferees::get($oid)['status'] === 'received' && !NgvReferees::recordOffline($oid, 'phone', 'Known two years through mentoring; recommends.', false, 'staff')['ok']);
$mid = NgvReferees::add($aid, [['name' => 'Never Answers', 'relationship' => 'coach', 'organisation' => '', 'email' => 'never@rf.test', 'phone' => '08039990002']])[0];
for ($i = 0; $i < NgvReferees::MAX_SENDS; $i++) NgvReferees::request($mid);
ck('refs: the link goes five times at most', (int) NgvReferees::get($mid)['requests'] === NgvReferees::MAX_SENDS && !NgvReferees::request($mid)['ok']);

/* ── The chase ──────────────────────────────────────────────────────── */
$cid = NgvReferees::add($aid, [['name' => 'Slow Ref', 'relationship' => 'coach', 'organisation' => '', 'email' => 'slow@rf.test', 'phone' => '08039990003']])[0];
NgvReferees::request($cid);
$nv->prepare("UPDATE ngv_referees SET requested_at = ? WHERE application_id = ? AND status = 'requested' AND id <> ?")->execute([gmdate('Y-m-d H:i:s'), $aid, $cid]);
ck('refs: nobody is chased before a week', NgvReferees::chase() === 0 || (int) NgvReferees::get($cid)['requests'] === 1);
$nv->prepare('UPDATE ngv_referees SET requested_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 8 * 86400), $cid]);
NgvReferees::chase();
ck('refs: a week without an answer, they are sent the link again', (int) NgvReferees::get($cid)['requests'] === 2);
$nv->prepare('UPDATE ngv_referees SET requested_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 8 * 86400), $cid]);
NgvReferees::chase();
$nv->prepare('UPDATE ngv_referees SET requested_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 8 * 86400), $cid]);
NgvReferees::chase();
ck('refs: the cron stops at three emails; staff may send more', (int) NgvReferees::get($cid)['requests'] === NgvReferees::AUTO_SENDS && NgvReferees::request($cid)['ok']);
$nv->prepare("UPDATE ngv_applications SET status = 'rejected' WHERE id = ?")->execute([$aid]);
$nv->prepare('UPDATE ngv_referees SET requested_at = ?, requests = 1 WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 8 * 86400), $cid]);
NgvReferees::chase();
ck('refs: nobody is chased for an application that was turned down', (int) NgvReferees::get($cid)['requests'] === 1);
$cr = (string) file_get_contents(AV_ROOT . '/tasks/cron.php');
ck('refs: the cron chases once a day', str_contains($cr, 'NgvReferees::chase()') && str_contains($cr, "metaGet('ngv_referees_chased')"));

/* ── A guarantor for everyone ───────────────────────────────────────── */
$nogid = (int) MemberRoster::create(['name' => 'Nobody Vouched', 'email' => 'nov@rf.test', 'phone' => '08036660000'], 'tester')['id'];
$nv->prepare('DELETE FROM ngv_participants WHERE member_id = ?')->execute([$nogid]);
NgvMember::ensureParticipant($nogid, ['name' => 'Nobody Vouched', 'email' => 'nov@rf.test']);
NgvMember::setAdmin($nogid, ['status' => 'active', 'start_date' => gmdate('Y-m-d')]);
$ck->prepare('UPDATE lms_users SET birth_year = 0, birthday = ? WHERE id = ?')->execute(['', $nogid]);
ck('guarantor: a vanguard enrolled without one has none on record', NgvGuarantor::of($nogid)['state'] === 'none');
ck('guarantor: …and is on the list of those without one', in_array($nogid, array_column(NgvGuarantor::missing(), 'member_id'), true));
$gg = ['g_name' => 'Chief Okafor', 'g_relationship' => 'community_leader', 'g_phone' => '08037770000', 'g_email' => 'chief@rf.test'];
ck('guarantor: recorded only once seen, with their ID', !NgvGuarantor::record($nogid, $gg, '', 'staff')['ok']);
ck('guarantor: the console\'s error speaks of the vanguard, not to them', NgvGuarantor::record($nogid, ['g_relationship' => ''] + $gg, 'NIN', 'staff')['error'] === 'Say how the guarantor knows them.');
ck('guarantor: not the vanguard\'s own email or phone', !NgvGuarantor::record($nogid, ['g_email' => 'nov@rf.test'] + $gg, 'NIN', 'staff')['ok'] && !NgvGuarantor::record($nogid, ['g_phone' => '0803 666 0000'] + $gg, 'NIN', 'staff')['ok']);
ck('guarantor: recorded at the console, they are seen and off the list', NgvGuarantor::record($nogid, $gg, 'NIN slip', 'staff')['ok']
   && NgvGuarantor::of($nogid)['state'] === 'seen' && NgvGuarantor::of($nogid)['source'] === 'console' && !in_array($nogid, array_column(NgvGuarantor::missing(), 'member_id'), true));
ck('guarantor: an adult\'s guarantor is not copied on their fines', Guardians::emailsFor($nogid) === []);
/* A child, known only by the birth year the office recorded. */
$kid = (int) MemberRoster::create(['name' => 'Young Vanguard', 'email' => 'young@rf.test'], 'tester')['id'];
$nv->prepare('DELETE FROM ngv_participants WHERE member_id = ?')->execute([$kid]);
NgvMember::ensureParticipant($kid, ['name' => 'Young Vanguard', 'email' => 'young@rf.test']);
NgvMember::setAdmin($kid, ['status' => 'active', 'start_date' => gmdate('Y-m-d')]);
$ck->prepare('UPDATE lms_users SET birth_year = ?, birthday = ? WHERE id = ?')->execute([(int) gmdate('Y') - 15, '01-01', $kid]);
ck('guarantor: a child is known as one from the birth year on record', NgvGuarantor::isMinor($kid) && !NgvGuarantor::isMinor($nogid));
ck('guarantor: a child\'s must be their parent or guardian', str_contains((string) NgvGuarantor::record($kid, $gg, 'NIN', 'staff')['error'], 'parent or guardian'));
ck('guarantor: …with an email', !NgvGuarantor::record($kid, ['g_relationship' => 'parent', 'g_email' => ''] + $gg, 'NIN', 'staff')['ok']);
ck('guarantor: a parent seen at the console is copied on the child\'s adverse notices', NgvGuarantor::record($kid, ['g_relationship' => 'parent', 'g_email' => 'parent.young@rf.test'] + $gg, 'Voter card', 'staff')['ok']
   && Guardians::emailsFor($kid) === ['parent.young@rf.test']);
/* One named on an application but never seen. */
$napp = NgvMember::submitApplication(['name' => 'Named Only', 'email' => 'named@rf.test', 'dob' => '1999-05-05', 'g_name' => 'Uncle Named', 'g_relationship' => 'other',
                                      'g_relationship_other' => 'uncle', 'g_phone' => '08031230000', 'consent' => true, 'understood' => true, 'source' => 'register']);
$nmid = (int) MemberRoster::create(['name' => 'Named Only', 'email' => 'named@rf.test'], 'tester')['id'];
$nv->prepare('UPDATE ngv_applications SET member_id = ? WHERE id = ?')->execute([$nmid, $napp]);
$nv->prepare('DELETE FROM ngv_participants WHERE member_id = ?')->execute([$nmid]);
NgvMember::ensureParticipant($nmid, ['name' => 'Named Only', 'email' => 'named@rf.test']);
NgvMember::setAdmin($nmid, ['status' => 'active', 'start_date' => gmdate('Y-m-d')]);
ck('guarantor: one only named on the form is "named, not seen", and still listed', NgvGuarantor::of($nmid)['state'] === 'named' && NgvGuarantor::of($nmid)['name'] === 'Uncle Named'
   && (array_values(array_filter(NgvGuarantor::missing(), static fn($x) => $x['member_id'] === $nmid))[0]['state'] ?? '') === 'named');
$nv->prepare('UPDATE ngv_applications SET g_present_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s'), $napp]);
ck('guarantor: seen at the desk, they count', NgvGuarantor::of($nmid)['state'] === 'seen' && NgvGuarantor::of($nmid)['source'] === 'application');

/* ── The form, the pages ────────────────────────────────────────────── */
$reg = (string) file_get_contents(AV_ROOT . '/academy/ngv/register.php');
ck('form: the registration asks for two referees and refuses without them', str_contains($reg, 'data-step="Referees"') && str_contains($reg, 'NgvReferees::clean($old')
   && str_contains($reg, "elseif (empty(\$refs['ok']))") && str_contains($reg, 'NgvReferees::add($id, $refs[\'clean\'])'));
ck('access: each new console action names the NGV desk trust', (NgvAccess::MAP['members']['ref_resend'] ?? '') === 'ngv_desk' && (NgvAccess::MAP['members']['ref_offline'] ?? '') === 'ngv_desk' && (NgvAccess::MAP['members']['guarantor_save'] ?? '') === 'ngv_desk');
$rClean = static fn(string $h): bool => $h !== '' && !str_contains($h, 'render_page: threw') && !str_contains($h, 'Fatal error') && !str_contains($h, 'Warning:');
$nv->prepare("UPDATE ngv_applications SET status = 'invited' WHERE id = ?")->execute([$aid]);
$pid = NgvReferees::add($aid, [['name' => 'Page Ref', 'relationship' => 'coach', 'organisation' => 'Club', 'email' => 'page@rf.test', 'phone' => '08039990009']])[0];
$tp = NgvReferees::request($pid)['token'];
$h = render_page(AV_ROOT . '/academy/ngv/reference.php', ['t' => $tp]);
ck('page: the referee\'s link opens the form, naming the applicant', $rClean($h) && str_contains($h, 'A reference for Kemi Applicant') && str_contains($h, 'name="rating[conduct]"') && str_contains($h, 'value="decline"'));
$_SERVER['REQUEST_METHOD'] = 'POST';
$h = render_page(AV_ROOT . '/academy/ngv/reference.php', ['t' => $tp], ['t' => $tp, 'do' => 'send'] + $good);
$_SERVER['REQUEST_METHOD'] = 'GET';
ck('page: sending it records the reference', $rClean($h) && str_contains($h, 'Thank you') && NgvReferees::get($pid)['status'] === 'received');
$h = render_page(AV_ROOT . '/academy/ngv/reference.php', ['t' => $tp]);
ck('page: the used link says it is closed', $rClean($h) && str_contains($h, 'no longer open'));
if (!defined('ADMIN_TOKEN')) define('ADMIN_TOKEN', 'suite-admin-token-0123456789abcdef0123456789');
$nv->prepare("UPDATE ngv_applications SET g_present_at = '' WHERE id = ?")->execute([$napp]);
$_COOKIE[AV_ADMIN_COOKIE] = av_admin_cookie_value(time() + 600, 'rf', 'superadmin', 't', av_secret());
$h = render_page(AV_ROOT . '/academy/ngv/members.php', ['m' => (string) $nmid]);
ck('page: the console lists vanguards without a guarantor and offers to record one', $rClean($h) && str_contains($h, 'Vanguards without a guarantor seen') && str_contains($h, 'data-act="guarantor_save"') && str_contains($h, 'id="gu_id"'));
ck('page: …and shows an application\'s references, with the concern', str_contains($h, 'References: ') && str_contains($h, 'raises a concern') && str_contains($h, 'data-act="ref_offline"'));
unset($_COOKIE[AV_ADMIN_COOKIE]);
$u = ['id' => $kid, 'name' => 'Young Vanguard']; $collabCsrf = 'x'; $isNgv = true;
ob_start(); include AV_ROOT . '/portal/views/ngvyear.php'; $h = (string) ob_get_clean();
ck('portal: a vanguard sees their guarantor on My year', $rClean($h) && str_contains($h, 'Your guarantor') && str_contains($h, 'Chief Okafor'));
$u = ['id' => $nmid, 'name' => 'Named Only'];
ob_start(); include AV_ROOT . '/portal/views/ngvyear.php'; $h = (string) ob_get_clean();
ck('portal: …and is told plainly when theirs has not come in yet', str_contains($h, 'Not seen yet') && str_contains($h, 'Bring them to the CACENTRE'));
