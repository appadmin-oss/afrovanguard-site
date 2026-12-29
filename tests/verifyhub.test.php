<?php
/**
 * tests/verifyhub.test.php — every document checked at verify.afrovanguard.org.ng (ADR 0038).
 *
 * Pinned: a code is read from a bare code, a hub address or any older verify
 * link; each prefix is answered by its issuer; a revoked or void document says
 * so and is never "not found"; a wrong check code is "not found"; NextGen and
 * CACENTRE are asked with a signed request (purpose "verify.") and their answer
 * is trimmed to the same shape; no secret means "could not check", not "fake";
 * the register refuses the actor's own document, needs a reason to withdraw,
 * audits both, and a withdrawal waits for a second admin; old emailed links
 * (?id=) still open.
 */
declare(strict_types=1);

$pdo = Database::pdo();
VerifyHub::ensure();
MeetingDiary::ensure();
ReferenceLetters::ensure();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
$sfx = bin2hex(random_bytes(4));
$actor = "registrar.$sfx@example.org";

/* ── Reading codes ── */
ck('hub: a bare code is upper-cased', VerifyHub::parse(' avr-1a2b3c4d5e ')['code'] === 'AVR-1A2B3C4D5E');
ck('hub: a hub address with an extra keeps the extra',
   VerifyHub::parse('https://verify.afrovanguard.org.ng/NGVR-1A2B3C4D5E.12') === ['code' => 'NGVR-1A2B3C4D5E', 'extra' => '12']);
ck('hub: the old Academy link, with ?serial= or the emailed ?id=',
   VerifyHub::parse('https://afrovanguard.org.ng/academy/verify.php?serial=AV-0123456789AB-2026')['code'] === 'AV-0123456789AB-2026'
   && VerifyHub::parse('https://afrovanguard.org.ng/academy/verify.php?id=AV-0123456789AB-2026')['code'] === 'AV-0123456789AB-2026');
ck('hub: an NGV certificate link gives code and id', VerifyHub::parse('/academy/ngv/certificate.php?id=7&c=NGV-ABCDEF0123') === ['code' => 'NGV-ABCDEF0123', 'extra' => '7']);
ck('hub: a CACENTRE payslip link gives code, id and month',
   VerifyHub::parse('https://cacentre.afrovanguard.org.ng/staff/payslip.php?id=4&p=2026-05&c=PS-ABCDEF0123') === ['code' => 'PS-ABCDEF0123', 'extra' => '4.2026-05']);
ck('hub: an NGG verify link gives the number and check', VerifyHub::parse('https://next.afrovanguard.org.ng/verify/NGG-RCP-2026-00012?c=ABCDABCDABCD') === ['code' => 'NGG-RCP-2026-00012', 'extra' => 'ABCDABCDABCD']);
ck('hub: each prefix goes to its issuer',
   VerifyHub::issuerOf('AVR-1A2B3C4D5E') === 'local' && VerifyHub::issuerOf('NGG-INV-2026-00001') === 'ngg' && VerifyHub::issuerOf('MEMQR-ABCDEFGH1234') === 'ngg'
   && VerifyHub::issuerOf('CAC-ABCDEF0123') === 'cacentre' && VerifyHub::issuerOf('PS-ABCDEF0123') === 'cacentre' && VerifyHub::issuerOf('XYZ-1') === '');
ck('hub: an unknown code is bad_code, never a lookup', VerifyHub::check('HELLO-WORLD', false)['result'] === 'bad_code');
ck('hub: the printed address is the hub', str_ends_with(VerifyHub::url('avr-1a2b3c4d5e'), '/AVR-1A2B3C4D5E') && str_ends_with(VerifyHub::url('NGV-ABCDEF0123', '7'), '/NGV-ABCDEF0123.7'));

/* ── Local documents ── */
$pdo->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, created_at) VALUES (?,?,'','member','active','2029-03-01 09:00:00')")->execute(["Ada Verify $sfx", "ada.$sfx@example.org"]);
$uid = (int) $pdo->lastInsertId();
$cs = 'AVC-' . strtoupper(bin2hex(random_bytes(5))) . '-2030Q3';
$pdo->prepare("INSERT INTO commitment_certificates (user_id, quarter, serial, commitment_pct, cpi, detail, status, issued_at) VALUES (?,?,?,?,?,?,?,?)")
    ->execute([$uid, '2030-Q3', $cs, 62, 620, '', 'valid', '2030-10-01 08:00:00']);
$c = VerifyHub::check($cs, false);
ck('hub: a commitment certificate is found and valid, with its holder', $c['result'] === 'found' && $c['status'] === 'valid' && $c['holder'] === "Ada Verify $sfx" && $c['issuer'] === 'Afrovanguard');
$pdo->prepare("UPDATE commitment_certificates SET status = 'revoked' WHERE serial = ?")->execute([$cs]);
ck('hub: a revoked one is found and says revoked', VerifyHub::check($cs, false)['status'] === 'revoked');
ck('hub: an unknown serial of a real shape is not_found', VerifyHub::check('AVR-0000000000', false)['result'] === 'not_found');

/* ── The register ── */
$bad = VerifyHub::register(['issuer' => 'cacentre', 'kind' => 'letter', 'title' => 'Internship letter', 'holder' => 'Me Myself', 'holder_email' => $actor, 'issued_on' => '2026-11-01'], $actor);
ck('register: never your own document', !$bad['ok'] && $bad['code'] === 'own_record');
ck('register: an unknown issuer is refused', !VerifyHub::register(['issuer' => 'acme', 'kind' => 'letter', 'title' => 'Letter', 'holder' => 'Bo Bee', 'issued_on' => '2026-11-01'], $actor)['ok']);
ck('register: a future date is refused', !VerifyHub::register(['issuer' => 'cacentre', 'kind' => 'letter', 'title' => 'Letter', 'holder' => 'Bo Bee', 'issued_on' => '2099-01-01'], $actor)['ok']);
$r = VerifyHub::register(['issuer' => 'cacentre', 'kind' => 'letter', 'title' => "Internship placement $sfx", 'holder' => 'Chidi Okafor', 'holder_email' => "chidi.$sfx@example.org",
                          'issued_on' => '2026-11-01', 'reference' => 'CAC/HR/14', 'note' => 'private <b>note</b>'], $actor);
ck('register: a document gets an AVD- code and a hub address', $r['ok'] && preg_match(VerifyHub::REGISTER_RE, $r['serial']) && str_ends_with($r['url'], '/' . $r['serial']));
$aud = static function (string $act, string $serial) use ($pdo): int { $st = $pdo->prepare('SELECT COUNT(*) FROM lms_audit WHERE action = ? AND target = ?'); $st->execute([$act, 'doc:' . $serial]); return (int) $st->fetchColumn(); };
ck('register: registering is audited', $aud('verify_register', $r['serial']) === 1);
$c = VerifyHub::check($r['serial'], false);
ck('register: it checks out as CACENTRE\'s letter, with its reference, and no private note',
   $c['result'] === 'found' && $c['status'] === 'valid' && $c['issuer'] === 'CACENTRE' && $c['kind'] === 'Letter' && $c['holder'] === 'Chidi Okafor'
   && $c['facts'] === [['Reference', 'CAC/HR/14']] && !str_contains(json_encode($c), 'private'));
ck('register: withdrawing needs a reason', VerifyHub::withdraw($r['serial'], 'no', $actor)['code'] === 'invalid');
ck('register: the holder cannot withdraw their own', VerifyHub::withdraw($r['serial'], 'Issued in error', "chidi.$sfx@example.org")['code'] === 'own_record');
ck('register: withdrawn, audited, and it still answers as revoked',
   VerifyHub::withdraw($r['serial'], 'Issued in error', $actor)['ok'] && $aud('verify_withdraw', $r['serial']) === 1 && VerifyHub::check($r['serial'], false)['status'] === 'revoked');
ck('register: a second withdrawal is refused', VerifyHub::withdraw($r['serial'], 'Issued in error', $actor)['code'] === 'revoked');
$held = Approvals::runHeld('verify_withdraw', ['serial' => $r['serial'], 'reason' => 'again please'], "$actor (approved by x)", []);
ck('register: the held withdrawal runs through the same guard', !$held['ok']);
ck('register: the list finds it by name', in_array($r['serial'], array_column(VerifyHub::registerList('Chidi'), 'serial'), true));

/* ── The other sites, on the connections they already share ── */
$seen = [];
$bridge = 'bridge-' . $sfx . str_repeat('k', 32);
$ssoWas = getenv('AV_SSO_SECRET');
putenv('AV_SSO_SECRET=' . $bridge);
$unb64 = static fn(string $x) => (string) base64_decode(strtr($x, '-_', '+/') . str_repeat('=', (4 - strlen($x) % 4) % 4), true);
/* A fake CACENTRE that checks the token as its doors do (cac/includes/staff/StaffVerify.php). */
VerifyHub::$transport = static function (string $url, string $body, array $headers) use (&$seen, $bridge, $unb64) {
    $seen = ['url' => $url, 'body' => $body, 'headers' => $headers];
    $tok = (string) (json_decode($body, true)['token'] ?? '');
    $p = explode('.', $tok);
    if (count($p) !== 3 || $p[0] !== 'v1' || !hash_equals(hash_hmac('sha256', $p[1], $bridge, true), $unb64($p[2]))) return ['code' => 403, 'body' => '{"ok":false,"error":"bad-signature"}'];
    $c = json_decode($unb64($p[1]), true);
    if (($c['aud'] ?? '') !== 'verify' || ($c['typ'] ?? '') !== 'verify.doc' || ($c['iss'] ?? '') !== 'av') return ['code' => 403, 'body' => '{"ok":false,"error":"wrong-door"}'];
    if ($c['code'] === 'CAC-ABCDEF0123' && $c['extra'] === '9')
        return ['code' => 200, 'body' => json_encode(['ok' => true, 'found' => true, 'status' => 'valid', 'kind' => 'Certificate of service', 'holder' => 'Ngozi Eze',
            'title' => str_repeat('Long title ', 40), 'issued_on' => '2026-03-02', 'facts' => [['Role', 'Tutor'], ['bad'], ['Dept', 'Learning']], 'secret' => 'leak'])];
    return ['code' => 200, 'body' => '{"ok":true,"found":false}'];
};
$c = VerifyHub::check('https://cacentre.afrovanguard.org.ng/staff/certificate.php?id=9&c=CAC-ABCDEF0123', false);
ck('remote: CACENTRE is asked at its verify door with the bridge token (AV_SSO_SECRET), the code inside the signature',
   $seen['url'] === CacTasks::site() . '/api/verify.php' && $c['result'] === 'found' && array_keys(json_decode($seen['body'], true)) === ['token']);
ck('remote: its answer is trimmed to the hub\'s shape',
   $c['issuer'] === 'CACENTRE' && $c['holder'] === 'Ngozi Eze' && mb_strlen($c['title']) <= 160 && $c['facts'] === [['Role', 'Tutor'], ['Dept', 'Learning']] && !isset($c['secret']));
ck('remote: a wrong check code is not_found', VerifyHub::check('CAC-ABCDEF0123.10', false)['result'] === 'not_found');
putenv('AV_SSO_SECRET=other-' . $sfx . str_repeat('z', 32));
ck('remote: a bridge key CACENTRE does not share is "could not check", never "fake"', VerifyHub::check('CAC-ABCDEF0123.9', false)['result'] === 'unavailable');
putenv('AV_SSO_SECRET=');
$seen = [];
ck('remote: no bridge, no request', VerifyHub::check('CAC-ABCDEF0123.9', false)['result'] === 'unavailable' && $seen === []);
putenv($ssoWas === false ? 'AV_SSO_SECRET' : 'AV_SSO_SECRET=' . $ssoWas);

$nggWas = getenv('NGG_WEBHOOK_SECRET');
putenv('NGG_WEBHOOK_SECRET=ngg-' . $sfx);
VerifyHub::$transport = static function (string $url, string $body, array $headers) use (&$seen, $sfx) {
    $seen = ['url' => $url];
    $h = []; foreach ($headers as $l) { [$k, $v] = array_map('trim', explode(':', $l, 2)); $h[$k] = $v; }
    $ok = hash_equals('sha256=' . hash_hmac('sha256', 'verify.' . $h['X-NGG-Timestamp'] . '.' . $body, 'ngg-' . $sfx), (string) ($h['X-NGG-Signature'] ?? ''));
    return $ok ? ['code' => 200, 'body' => '{"ok":true,"found":true,"status":"superseded","kind":"Receipt","holder":"Ada O.","title":"Payment","issued_on":"2026-01-05"}'] : ['code' => 401, 'body' => '{}'];
};
$c = VerifyHub::check('NGG-RCP-2026-00012.ABCDABCDABCD', false);
ck('remote: NextGen is asked with the NGG shared secret under the purpose "verify."',
   str_ends_with($seen['url'], '/api/hooks/verify.php') && $c['result'] === 'found' && $c['status'] === 'superseded' && $c['issuer'] === 'NextGen Genius');
putenv($nggWas === false ? 'NGG_WEBHOOK_SECRET' : 'NGG_WEBHOOK_SECRET=' . $nggWas);
VerifyHub::$transport = null;

/* ── Wiring ── */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('wiring: the register actions are management-only and the withdrawal is held',
   str_contains($api, "'vdoc_list', 'vdoc_register', 'vdoc_withdraw', 'vdoc_check'") && str_contains($api, "Approvals::hold('verify_withdraw'")
   && ($ownAt = strpos($api, 'if (VerifyHub::own((string) $vd[\'holder_email\'], av_admin_actor()) && !AdminRoles::solo(av_admin_actor())) json_out(')) !== false
   && $ownAt < strpos($api, "Approvals::hold('verify_withdraw'"));
$ht = (string) file_get_contents(AV_ROOT . '/.htaccess');
ck('wiring: the verify subdomain lands on the hub', str_contains($ht, 'RewriteCond %{HTTP_HOST} ^verify\. [NC]') && str_contains($ht, 'verify/index.php?code=$1'));
ck('wiring: the certificate email links to the hub, not the ?id= the page ignored',
   !str_contains((string) file_get_contents(AV_ROOT . '/lib/Notify.php'), "academy/verify.php?id=") && str_contains((string) file_get_contents(AV_ROOT . '/academy/verify.php'), "\$_GET['id']"));
