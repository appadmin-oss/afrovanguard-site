<?php
/**
 * tests/ngvproof.test.php — the rest of the CACENTRE intern form (batch N7).
 *
 *   • The email address is proved with a 6-digit code before the form: HMAC
 *     stored, 15 minutes, 5 tries claimed before comparing, 5 codes an hour
 *     an address. The proof is signed; the address filed is the proved one.
 *   • The exact words of the consent box are kept, once, and the application
 *     points at them.
 *   • Card photos: a blank or drawn picture is refused, and an officer looks
 *     at each new photo (CardPhoto tests cover the rules; this covers the page).
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);
require_once __DIR__ . '/_ngvdesk.php';

$nv = NgvDb::pdo();
NgvEmailProof::ensure();
$nv->exec("DELETE FROM ngv_email_codes WHERE email LIKE '%@ev.test'");
$nv->exec("DELETE FROM ngv_applications WHERE email LIKE '%@ev.test'");

/* ── The code ───────────────────────────────────────────────────────── */
/* A fresh network for each run: the per-network limit is kept on disk between runs. */
$net = '10.' . random_int(0, 255) . '.' . random_int(0, 255) . '.';
ck('proof: an address that is not one gets no code', !NgvEmailProof::send('nope', $net . '1')['ok']);
$r = NgvEmailProof::send('Ada@EV.test', $net . '1');
$code = NgvEmailProof::$lastCode;
$row = $nv->query("SELECT * FROM ngv_email_codes WHERE email = 'ada@ev.test' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
ck('proof: a 6-digit code is sent, and only its HMAC is kept', $r['ok'] && preg_match('/^\d{6}$/', $code) === 1 && strlen((string) $row['code_hmac']) === 64 && !str_contains((string) $row['code_hmac'], $code));
ck('proof: it lives 15 minutes', abs(strtotime((string) $row['expires_at'] . ' UTC') - time() - 900) <= 5);
$wrong = $code === '000000' ? '111111' : '000000';
ck('proof: a wrong code is refused', !NgvEmailProof::check('ada@ev.test', $wrong)['ok']);
$ok = NgvEmailProof::check('ADA@ev.test', $code);
ck('proof: the right code proves the address, any case', $ok['ok'] && NgvEmailProof::proven((string) $ok['proof']) === 'ada@ev.test');
ck('proof: a code works once', !NgvEmailProof::check('ada@ev.test', $code)['ok']);
NgvEmailProof::send('bo@ev.test', $net . '2'); $bc = NgvEmailProof::$lastCode;
for ($i = 0; $i < NgvEmailProof::TRIES; $i++) NgvEmailProof::check('bo@ev.test', $bc === '000000' ? '111111' : '000000');
ck('proof: five wrong tries burn the code, even the right one fails after', !NgvEmailProof::check('bo@ev.test', $bc)['ok']);
NgvEmailProof::send('cy@ev.test', $net . '3'); $c1 = NgvEmailProof::$lastCode;
NgvEmailProof::send('cy@ev.test', $net . '3'); $c2 = NgvEmailProof::$lastCode;
ck('proof: a new code replaces the old', ($c1 === $c2 || !NgvEmailProof::check('cy@ev.test', $c1)['ok']) && NgvEmailProof::check('cy@ev.test', $c2)['ok']);
ck('proof: …and the old one does not come back once the new one is used', $c1 === $c2 || !NgvEmailProof::check('cy@ev.test', $c1)['ok']);
NgvEmailProof::send('dee@ev.test', $net . '4'); $dc = NgvEmailProof::$lastCode;
$nv->exec("UPDATE ngv_email_codes SET expires_at = '2000-01-01 00:00:00' WHERE email = 'dee@ev.test'");
ck('proof: an expired code is refused', !NgvEmailProof::check('dee@ev.test', $dc)['ok']);
for ($i = 0; $i < 6; $i++) $last = NgvEmailProof::send('flood@ev.test', $net . (10 + $i));
ck('proof: five codes an hour to one address, then no more', !$last['ok'] && str_contains($last['error'], 'several codes'));

/* ── The proof ──────────────────────────────────────────────────────── */
$p = NgvEmailProof::sign('eve@ev.test', time() + 60);
ck('proof: a signed proof reads back', NgvEmailProof::proven($p) === 'eve@ev.test');
[$b, $x, $m] = explode('.', $p);
ck('proof: a changed address breaks it', NgvEmailProof::proven(base64_encode('mallory@ev.test') . '.' . $x . '.' . $m) === '');
ck('proof: a changed expiry breaks it', NgvEmailProof::proven($b . '.' . ($x + 99999) . '.' . $m) === '');
ck('proof: an expired proof proves nothing', NgvEmailProof::proven(NgvEmailProof::sign('eve@ev.test', time() - 1)) === '' && NgvEmailProof::proven('junk') === '');

/* ── The form ───────────────────────────────────────────────────────── */
$rClean = static fn(string $h): bool => $h !== '' && !str_contains($h, 'render_page: threw') && !str_contains($h, 'Fatal error') && !str_contains($h, 'Warning:');
unset($_COOKIE[NgvEmailProof::COOKIE]);
$keepIp = $_SERVER['REMOTE_ADDR'] ?? null;
$_SERVER['REMOTE_ADDR'] = $net . '200';   // the form's own limits are per network and per address, kept on disk
$tag = bin2hex(random_bytes(3));
$h = render_page(AV_ROOT . '/academy/ngv/register.php');
ck('form: without a proved address, only the email step shows', $rClean($h) && str_contains($h, 'id="evform"') && str_contains($h, 'Email me a code') && !str_contains($h, 'name="ec_name"'));
$_SERVER['REQUEST_METHOD'] = 'POST';
$h = render_page(AV_ROOT . '/academy/ngv/register.php', [], ['ev_step' => 'send', 'ev_email' => 'form.' . $tag . '@ev.test']);
$fc = NgvEmailProof::$lastCode;
ck('form: asking for a code moves to the code box', $rClean($h) && str_contains($h, 'name="ev_code"') && str_contains($h, 'We have emailed a 6-digit code to form.' . $tag . '@ev.test'));
$h = render_page(AV_ROOT . '/academy/ngv/register.php', [], ['ev_step' => 'check', 'ev_email' => 'form.' . $tag . '@ev.test', 'ev_code' => $fc]);
ck('form: the right code opens the form, the address fixed', $rClean($h) && str_contains($h, 'name="ec_name"') && str_contains($h, 'Applying as <b>form.' . $tag . '@ev.test</b>') && preg_match('/name="email"[^>]*readonly value="form.' . $tag . '@ev.test"/', $h) === 1);
unset($_COOKIE[NgvEmailProof::COOKIE]);
$post = ['name' => 'Form Person', 'email' => 'form.' . $tag . '@ev.test', 'phone' => '08030001111', 'dob' => '2000-02-02', 'availability' => 'Saturdays', 'consent' => '1',
         'g_name' => 'Gee Guarantor', 'g_relationship' => 'employer', 'g_phone' => '08030002222', 'g_email' => 'gee@ev.test',
         'ec_name' => 'Em Contact', 'ec_phone' => '08030003333',
         'r1_name' => 'Rae Teacher', 'r1_relationship' => 'teacher', 'r1_email' => 'rae@ev.test', 'r1_phone' => '08030004444',
         'r2_name' => 'Sam Pastor', 'r2_relationship' => 'pastor', 'r2_email' => 'sam@ev.test', 'r2_phone' => '08030005555'];
foreach (NgvRegistration::questions() as $qi => $qq) $post['q'][$qi] = $qq['answer'];
foreach (NgvRegistration::centres() as $cn => $_) { $post['centre'] = $cn; break; }
$h = render_page(AV_ROOT . '/academy/ngv/register.php', [], $post);
ck('form: sent without a proved address, nothing is filed', str_contains($h, 'Confirm your email address first') && (int) $nv->query("SELECT COUNT(*) FROM ngv_applications WHERE email LIKE '%@ev.test'")->fetchColumn() === 0);
$_COOKIE[NgvEmailProof::COOKIE] = NgvEmailProof::sign('proved.' . $tag . '@ev.test', time() + 600);
$h = render_page(AV_ROOT . '/academy/ngv/register.php', [], ['email' => 'typed.other@ev.test'] + $post);
$app = $nv->query("SELECT * FROM ngv_applications WHERE email LIKE '%@ev.test' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
ck('form: with a proof, the application is filed under the PROVED address, whatever was posted', $rClean($h) && ($app['email'] ?? '') === 'proved.' . $tag . '@ev.test');
ck('form: …with its two referees', count(NgvReferees::forApp((int) ($app['id'] ?? 0))) === 2);
$ct = NgvRegistration::consentText((string) ($app['consent_sha'] ?? ''));
ck('consent: the application points at the exact words agreed, kept with their version', $ct !== null && $ct['body'] === NgvRegistration::CONSENT_TEXT && $ct['version'] === NgvRegistration::CONSENT_VERSION);
ck('consent: the words are kept once, however many agree', NgvRegistration::recordConsentText() === $app['consent_sha']
   && (int) $nv->query("SELECT COUNT(*) FROM ngv_consent_texts WHERE sha = " . $nv->quote((string) $app['consent_sha']))->fetchColumn() === 1);
ck('consent: different words are a different record', NgvRegistration::recordConsentText('Other words.') !== $app['consent_sha']);
$_SERVER['REQUEST_METHOD'] = 'GET';
if ($keepIp === null) unset($_SERVER['REMOTE_ADDR']); else $_SERVER['REMOTE_ADDR'] = $keepIp;
unset($_COOKIE[NgvEmailProof::COOKIE]);

/* ── Card photos wait for an officer, on the register page ─────────── */
$pid = (int) MemberRoster::create(['name' => 'Pic Vanguard', 'email' => 'pic@ev.test'], 'tester')['id'];
$nv->prepare('DELETE FROM ngv_participants WHERE member_id = ?')->execute([$pid]);
NgvMember::ensureParticipant($pid, ['name' => 'Pic Vanguard', 'email' => 'pic@ev.test']);
NgvMember::setAdmin($pid, ['status' => 'active', 'start_date' => gmdate('Y-m-d')]);
Prefs::set($pid, 'card_photo', '/uploads/cards/pic.jpg'); Prefs::set($pid, CardPhoto::CHECKED, '');
ck('photos: a vanguard\'s unchecked photo is waiting', in_array($pid, array_column(CardPhoto::waiting(), 'member_id'), true));
ck('access: the photo actions need the NGV attendance trust', (NgvAccess::MAP['attendance']['photo_ok'] ?? '') === 'ngv_attendance' && (NgvAccess::MAP['attendance']['photo_reject'] ?? '') === 'ngv_attendance');
if (!defined('ADMIN_TOKEN')) define('ADMIN_TOKEN', 'suite-admin-token-0123456789abcdef0123456789');
$_COOKIE[AV_ADMIN_COOKIE] = av_admin_cookie_value(time() + 600, 'ev', 'superadmin', 't', av_secret());
$h = render_page(AV_ROOT . '/academy/ngv/attendance.php');
ck('photos: the register page shows it for an officer to confirm or turn down', $rClean($h) && str_contains($h, 'Card photos waiting for an officer') && str_contains($h, 'data-photo-ok="' . $pid . '"') && str_contains($h, 'data-photo-no="' . $pid . '"'));
CardPhoto::confirm($pid, 'officer');
$h = render_page(AV_ROOT . '/academy/ngv/attendance.php');
ck('photos: once confirmed it leaves the list', !str_contains($h, 'data-photo-ok="' . $pid . '"'));
unset($_COOKIE[AV_ADMIN_COOKIE]);
