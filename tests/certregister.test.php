<?php
/**
 * tests/certregister.test.php — the certificate register (lib/CertRegister.php):
 * revoke keeps the row, verify says "Revoked on <date>" without the reason,
 * a revoked certificate is not served to the learner, a staff issue needs a
 * reason and an override needs its own, every change leaves audit rows, the
 * learner confirms the printed name once, and the Studio actions are refused
 * to editors (403) and to a signed-in learner (401). Also the one-line fit of
 * a medium-length name ("Audit Learner A") and the extra certificate lines.
 */
declare(strict_types=1);
require_once AV_ROOT . '/academy/_cert.php';

$crDb = Database::pdo();
$crTag = 'cr' . getmypid();
$crUser = static function (string $name, string $role = 'learner') use ($crDb, $crTag): int {
    static $n = 0; $n++;
    $crDb->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, email_verified) VALUES (?,?,'x',?,'active',1)")
        ->execute([$name, strtolower(preg_replace('/[^a-z]/i', '', $name)) . '.' . $crTag . '.' . $n . '@test.invalid', $role]);
    return (int) $crDb->lastInsertId();
};
$crSignIn = static function (int $uid) use ($crDb): void {
    if ($uid > 0) {
        $tok = bin2hex(random_bytes(20));
        $crDb->prepare('INSERT INTO lms_sessions (user_id, token_hash, expires_at) VALUES (?,?,?)')->execute([$uid, hash('sha256', $tok), gmdate('Y-m-d H:i:s', time() + 3600)]);
        $_COOKIE[LmsAuth::COOKIE] = $tok;
    } else unset($_COOKIE[LmsAuth::COOKIE]);
    (new ReflectionProperty('LmsAuth', 'checked'))->setValue(null, false);
    (new ReflectionProperty('LmsAuth', 'cache'))->setValue(null, null);
};
$ac = new AcademyRepository(); $lms = new LmsRepository();
$slug = $ac->save(['title' => 'Register Course ' . $crTag, 'summary' => 's', 'status' => 'published', 'access_type' => 'open',
                   'outcomes' => "Run a ward meeting\n- Write clear minutes\nSpeak for a community"]);
$course = $ac->bySlug($slug, true); $cid = (int) $course['id'];
$mid = $lms->addModule($cid, 'M');
$lesson = $lms->lessonById($lms->saveLesson(['module_id' => $mid, 'slug' => 'reg-l1-' . $crTag, 'title' => 'One', 'body_html' => '<p>x</p>', 'video_url' => '', 'duration_min' => 150]));

$earned = $crUser('Audit Learner A');
$lms->enrol($earned, $cid); $lms->markComplete($earned, $lesson);
/* Every course requires the panel presentation (ADR 0047); these learners have passed it. */
av_test_presented($earned, $cid);
$cert = $lms->issueCertificate($earned, $cid);
ck('register: an earned certificate is issued, valid', $cert !== null && ($cert['status'] ?? '') === 'valid');
$certId = (int) $cert['id'];
$evs = CertRegister::events($certId);
ck('audit: the earned issue is in the trail', count($evs) === 1 && $evs[0]['action'] === 'issued');

/* ══ Revoke keeps the row ════════════════════════════════════════════ */
$r = CertRegister::revoke($certId, '');
ck('revoke: refused without a reason', empty($r['ok']) && $r['code'] === 'reason');
$r = CertRegister::revoke($certId, 'Plagiarised final assignment', 'registrar@afrovanguard.org.ng');
$row = $crDb->query('SELECT * FROM certificates WHERE id = ' . $certId)->fetch(PDO::FETCH_ASSOC);
ck('revoke: the row is kept', $row !== false && $row['serial'] === $cert['serial']);
ck('revoke: status, when, who and why recorded', $row['status'] === 'revoked' && $row['revoked_at'] !== null && $row['revoked_by'] === 'registrar@afrovanguard.org.ng' && $row['revoke_reason'] === 'Plagiarised final assignment');
ck('revoke: twice is refused', CertRegister::revoke($certId, 'again and again')['code'] === 'already');
ck('revoke: the learner no longer holds it (getCertificate), but the row is there (certificateRow)', $lms->getCertificate($earned, $cid) === null && $lms->certificateRow($earned, $cid) !== null);
ck('revoke: and it is not re-issued by finishing again', $lms->issueCertificate($earned, $cid) === null && $lms->completeIfDone($earned, $cid)['cert'] === null);
ck('revoke: the old roster button revokes softly too, with a reason', (bool) preg_match("~case 'cert_revoke':.*?revokeCertificate\\(.*?reason~s", (string) file_get_contents(AV_ROOT . '/admin/api.php'))
   && !str_contains((string) file_get_contents(AV_ROOT . '/lib/LmsRepository.php'), 'DELETE FROM certificates'));

/* ══ verify.php shows revoked, never the reason ══════════════════════ */
$html = render_page(AV_ROOT . '/academy/verify.php', ['serial' => $cert['serial']]);
ck('verify: a revoked certificate says "Revoked on <date>"', str_contains($html, 'Certificate revoked') && (bool) preg_match('/Revoked on \d{1,2} [A-Z][a-z]+ \d{4}/', $html));
ck('verify: the reason is never shown publicly', !str_contains($html, 'Plagiarised'));
ck('verify: it does not claim the certificate is authentic', !str_contains($html, 'This certificate is authentic'));

/* ══ The learner is not served a revoked certificate ═════════════════ */
$crSignIn($earned);
$page = render_page(AV_ROOT . '/academy/certificate.php', ['course' => $slug]);
ck('learner: a revoked certificate is not served (no PNG)', !str_contains($page, 'IHDR') && str_contains($page, 'This certificate has been withdrawn'));
ck('learner: the page says why in general terms, not the reason', !str_contains($page, 'Plagiarised') && str_contains($page, 'academy@afrovanguard.org.ng'));
$crSignIn(0);

/* ══ Reinstate ═══════════════════════════════════════════════════════ */
ck('reinstate: refused without a reason', CertRegister::reinstate($certId, 'no')['code'] === 'reason');
$r = CertRegister::reinstate($certId, 'Appeal upheld by the board');
$row = $crDb->query('SELECT * FROM certificates WHERE id = ' . $certId)->fetch(PDO::FETCH_ASSOC);
ck('reinstate: valid again, revocation fields cleared', !empty($r['ok']) && $row['status'] === 'valid' && $row['revoked_at'] === null);
ck('reinstate: verify says verified again', str_contains(render_page(AV_ROOT . '/academy/verify.php', ['serial' => $cert['serial']]), 'Certificate verified'));
$acts = array_column(CertRegister::events($certId), 'action');
ck('audit: issue, revoke and reinstate are all in the trail, newest first', $acts === ['reinstated', 'revoked', 'issued']);
$au = $crDb->query("SELECT action FROM lms_audit WHERE target = " . $crDb->quote((string) $cert['serial']) . " ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
ck('audit: and in the Studio-wide trail (lms_audit)', in_array('cert_revoked', $au, true) && in_array('cert_reinstated', $au, true));
ck('audit: the trail keeps the reason', CertRegister::events($certId)[1]['reason'] === 'Plagiarised final assignment');

/* ══ Name confirmation ═══════════════════════════════════════════════ */
$crSignIn($earned);
$page = render_page(AV_ROOT . '/academy/certificate.php', ['course' => $slug]);
ck('name: before the first certificate the learner is asked to confirm the name', str_contains($page, 'Confirm the name on your certificate')
   && str_contains($page, 'This cannot be changed later without contacting the Academy') && !str_contains($page, 'IHDR'));
$_SERVER['REQUEST_METHOD'] = 'POST';
$page = render_page(AV_ROOT . '/academy/certificate.php', ['course' => $slug], ['csrf' => 'forged', 'agree' => '1', 'printed_name' => 'Mallory']);
ck('name: a forged form is refused', CertRegister::get($certId)['name_confirmed_at'] === null);
$page = render_page(AV_ROOT . '/academy/certificate.php', ['course' => $slug], ['csrf' => av_csrf_token(), 'printed_name' => 'Audit Learner A']);
ck('name: the box must be ticked', CertRegister::get($certId)['name_confirmed_at'] === null && str_contains($page, 'Tick the box'));
render_page(AV_ROOT . '/academy/certificate.php', ['course' => $slug], ['csrf' => av_csrf_token(), 'agree' => '1', 'printed_name' => "  Audit   Learner A \t"]);
$_SERVER['REQUEST_METHOD'] = 'GET';
$c = CertRegister::get($certId);
ck('name: stored on the certificate row, cleaned', $c['printed_name'] === 'Audit Learner A' && $c['name_confirmed_at'] !== null);
ck('name: once — a second confirmation is refused', CertRegister::confirmName($certId, $earned, 'Somebody Else')['code'] === 'already' && CertRegister::get($certId)['printed_name'] === 'Audit Learner A');
ck('name: nobody confirms another learner\'s', CertRegister::confirmName($certId, $earned + 999, 'X')['code'] === 'missing');
$txt = render_page(AV_ROOT . '/academy/certificate.php', ['course' => $slug, 'format' => 'txt']);
ck('name: then the certificate is served, with the confirmed name', str_contains($txt, 'Audit Learner A') && str_contains($txt, (string) $cert['serial']));
$png = render_page(AV_ROOT . '/academy/certificate.php', ['course' => $slug]);
ck('name: and the image renders', str_contains($png, 'IHDR') || str_contains($png, 'Certificate of Completion'));
$crSignIn(0);
ck('name: staff correction needs a reason', CertRegister::correctName($certId, 'Audit Learner-A', 'x')['code'] === 'reason');
$r = CertRegister::correctName($certId, 'Audit Learner-Adeyemi', 'Learner wrote in with ID');
ck('name: staff correction is stored and audited with the old name', !empty($r['ok']) && CertRegister::get($certId)['printed_name'] === 'Audit Learner-Adeyemi'
   && CertRegister::events($certId)[0]['action'] === 'name_corrected' && str_contains((string) CertRegister::events($certId)[0]['detail'], 'Audit Learner A'));
ck('name: verify shows the printed name', str_contains(render_page(AV_ROOT . '/academy/verify.php', ['serial' => $cert['serial']]), 'Audit Learner-Adeyemi'));

/* ══ Staff issue: reason, requirements, override ═════════════════════ */
$not = $crUser('Not Done Learner'); $lms->enrol($not, $cid);
ck('issue: without the presentation even an override is refused', CertRegister::issue($not, $cid, 'Offline cohort attendance', true, 'Completed the course in person, register signed')['code'] === 'presentation' && $lms->certificateRow($not, $cid) === null);
av_test_presented($not, $cid);
ck('issue: refused without a reason', CertRegister::issue($not, $cid, '')['code'] === 'reason');
ck('issue: requirements are checked by default', CertRegister::issue($not, $cid, 'Offline cohort attendance')['code'] === 'requirements' && $lms->certificateRow($not, $cid) === null);
ck('issue: an override needs its own written reason', CertRegister::issue($not, $cid, 'Offline cohort attendance', true, '')['code'] === 'override_reason' && $lms->certificateRow($not, $cid) === null);
$r = CertRegister::issue($not, $cid, 'Offline cohort attendance', true, 'Completed the course in person, register signed', 'admin@afrovanguard.org.ng');
$nc = $lms->certificateRow($not, $cid);
ck('issue: with both reasons the override issues, recorded as such', !empty($r['ok']) && $r['override'] === true && $nc !== null
   && $nc['issued_by'] === 'admin@afrovanguard.org.ng' && str_contains((string) $nc['issue_reason'], 'Override: Completed the course in person'));
ck('audit: the override is in the trail', CertRegister::events((int) $nc['id'])[0]['action'] === 'issued_override');
ck('issue: a second issue is refused', CertRegister::issue($not, $cid, 'Offline cohort attendance')['code'] === 'exists');
$met = $crUser('Met Learner'); $lms->enrol($met, $cid); $lms->markComplete($met, $lesson); av_test_presented($met, $cid);
$r = CertRegister::issue($met, $cid, 'Paper record reconciled');
ck('issue: a learner who met the requirements needs no override', !empty($r['ok']) && $r['override'] === false && CertRegister::events((int) $r['cert']['id'])[0]['action'] === 'issued');
CertRegister::revoke((int) $r['cert']['id'], 'Issued to the wrong account');
ck('issue: over a revoked certificate it is refused — reinstate instead', CertRegister::issue($met, $cid, 'Paper record reconciled')['code'] === 'revoked');

/* ══ The register list ═══════════════════════════════════════════════ */
$reg = CertRegister::list(['course' => $cid]);
ck('register: lists every certificate of the course', $reg['total'] === 3);
ck('register: filter by status', CertRegister::list(['course' => $cid, 'status' => 'revoked'])['total'] === 1 && CertRegister::list(['course' => $cid, 'status' => 'valid'])['total'] === 2);
ck('register: search by serial', CertRegister::list(['q' => (string) $cert['serial']])['total'] === 1);
ck('register: filter by issued date', CertRegister::list(['course' => $cid, 'from' => gmdate('Y-m-d')])['total'] === 3 && CertRegister::list(['course' => $cid, 'to' => '2000-01-01'])['total'] === 0);
ck('register: pages', CertRegister::list(['course' => $cid, 'per' => 2])['pages'] === 2);

/* ══ Content: grade, hours, outcomes ═════════════════════════════════ */
$ct = CertRegister::content(CertRegister::get($certId));
ck('content: hours from lesson durations', $ct['hours_line'] === '2.5 hours of learning');
ck('content: outcomes from the course, bullets stripped', $ct['outcomes'] === ['Run a ward meeting', 'Write clear minutes', 'Speak for a community']);
ck('content: no grade on an ungraded course', $ct['grade_line'] === '');
ck('content: hours wording', CertRegister::hoursLine(0) === '' && CertRegister::hoursLine(45) === '45 minutes of learning' && CertRegister::hoursLine(60) === '1 hour of learning');
$fake = static fn(string $t, float $px): float => mb_strlen($t) * $px * 0.5;
$ex = avac_cert_extras(500, 821, 'with a final grade of 84%', '12 hours of learning', ['One', 'Two'], $fake);
ck('content: the grade and hours share a line, then the outcomes', $ex[0]['text'] === 'with a final grade of 84% · 12 hours of learning' && $ex[1]['text'] === 'LEARNING OUTCOMES' && count($ex) === 4);
$ex = avac_cert_extras(740, 821, '', '', ['One', 'Two', 'Three', 'Four'], $fake);
ck('content: outcomes that do not fit are counted, never cut', end($ex)['kind'] === 'more' && end($ex)['top'] + 20 <= 821 && count($ex) === 3);

/* ══ The medium-length name sets on one line ═════════════════════════ */
if (avac_cert_font_paths() !== null) {
    $m = static fn(string $t, float $px): float => avac_cert_measure(AV_ROOT . AVAC_CERT_FONTS['serif600'], $t, $px);
    $L = avac_cert_layout('Audit Learner A', 'Register Course', 'course', $m);
    ck('cert fit: "Audit Learner A" is one line (no orphaned initial), within 700', $L['name']['lines'] === ['Audit Learner A'] && $L['name']['width'] <= 700 && $L['name']['size'] >= 84);
    ck('cert fit: a genuinely long name still takes two lines', count(avac_cert_layout('Adaeze Okonkwo-Bello', 'T', 'course', $m)['name']['lines']) === 2);
    $tr = null;
    avac_cert_render('Audit Learner A', 'course', 'Register Course', '2026-12-01', 'AV-TEST-2026', $tr, 'with a final grade of 84%', ['hours' => '2.5 hours of learning', 'outcomes' => ['Run a ward meeting']]);
    ck('cert png: the grade, hours and outcomes are drawn', in_array('with a final grade of 84% · 2.5 hours of learning', $tr, true) && in_array('• Run a ward meeting', $tr, true));
}

/* ══ Role gating over HTTP: editor 403, learner 401, admin 200 ═══════ */
if (!defined('ADMIN_TOKEN')) define('ADMIN_TOKEN', 'cr-test-admin-token-0123456789abcdef0123456789');
$crKeep = getenv('AV_ADMIN_TOKEN'); putenv('AV_ADMIN_TOKEN=' . ADMIN_TOKEN);
$crPort = 0;
if ($pr = @stream_socket_server('tcp://127.0.0.1:0', $e1, $e2)) { $nm = (string) stream_socket_get_name($pr, false); $crPort = (int) substr($nm, strrpos($nm, ':') + 1); fclose($pr); }
$crLog = tempnam(sys_get_temp_dir(), 'avcr');
$crProc = $crPort > 0 ? @proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $crPort, AV_ROOT . '/router.php'], [0 => ['pipe', 'r'], 1 => ['file', $crLog, 'a'], 2 => ['file', $crLog, 'a']], $crPipes, AV_ROOT) : null;
$crUp = false;
if (is_resource($crProc)) for ($i = 0; $i < 100 && !$crUp; $i++) { $s = @fsockopen('127.0.0.1', $crPort, $e1, $e2, 0.2); if ($s) { fclose($s); $crUp = true; } else usleep(50000); }
$crHttp = static function (string $q, array $hdr = [], ?array $post = null) use ($crPort): array {
    $opt = ['method' => $post === null ? 'GET' : 'POST', 'ignore_errors' => true, 'timeout' => 20, 'header' => implode("\r\n", array_merge(['Content-Type: application/json'], $hdr))];
    if ($post !== null) $opt['content'] = (string) json_encode($post);
    $raw = (string) @file_get_contents('http://127.0.0.1:' . $crPort . '/admin/api.php?action=' . $q, false, stream_context_create(['http' => $opt]));
    $code = 0; foreach ($http_response_header ?? [] as $h) if (preg_match('~^HTTP/\S+ (\d{3})~', $h, $mm)) $code = (int) $mm[1];
    return [$code, json_decode($raw, true), $raw];
};
if (!$crUp) {
    echo "  (skipped: could not start a loopback HTTP server)\n";
} else {
    $edCookie = 'Cookie: ' . AV_ADMIN_COOKIE . '=' . av_admin_cookie_value(time() + 600, 'n1', 'editor', 't', av_secret(), true);
    $adCookie = 'Cookie: ' . AV_ADMIN_COOKIE . '=' . av_admin_cookie_value(time() + 600, 'n2', 'admin', 't', av_secret(), true);
    [$code] = $crHttp('people_list&q=' . $crTag, [$edCookie]);
    ck('gate: an editor gets 403 on the learners list', $code === 403);
    [$code] = $crHttp('people_get&id=' . $earned, [$edCookie]);
    ck('gate: an editor gets 403 on a person record', $code === 403);
    [$code] = $crHttp('creg_list', [$edCookie]);
    ck('gate: an editor gets 403 on the register', $code === 403);
    [$code] = $crHttp('people_export', [$edCookie]);
    ck('gate: an editor gets 403 on the export', $code === 403);
    [$code] = $crHttp('creg_revoke', [$edCookie, 'X-CSRF-Token: ' . av_csrf_token()], ['id' => $certId, 'reason' => 'editor tries it']);
    ck('gate: an editor cannot revoke (403), and the certificate stays valid', $code === 403 && CertRegister::get($certId)['status'] === 'valid');
    $lt = bin2hex(random_bytes(20));
    $crDb->prepare('INSERT INTO lms_sessions (user_id, token_hash, expires_at) VALUES (?,?,?)')->execute([$earned, hash('sha256', $lt), gmdate('Y-m-d H:i:s', time() + 3600)]);
    [$code] = $crHttp('people_list', ['Cookie: ' . LmsAuth::COOKIE . '=' . $lt]);
    ck('gate: a signed-in learner is refused (401, not an admin)', $code === 401);
    [$code] = $crHttp('creg_file&id=' . $certId, ['Cookie: ' . LmsAuth::COOKIE . '=' . $lt]);
    ck('gate: a learner cannot download another\'s certificate through the Studio', $code === 401);
    [$code, $j] = $crHttp('people_list&q=' . $crTag, [$adCookie]);
    ck('gate: an admin gets the list', $code === 200 && !empty($j['ok']) && $j['total'] >= 3);
    [$code, $j] = $crHttp('people_get&id=' . $earned, [$adCookie]);
    ck('gate: an admin opens the record, and the opening is logged', $code === 200 && !empty($j['ok'])
       && (int) $crDb->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'people_view' AND target = 'user#" . $earned . "'")->fetchColumn() >= 1);
    [$code, $j, $raw] = $crHttp('people_export&q=' . $crTag, [$adCookie]);
    ck('gate: an admin exports CSV, and the export is logged', $code === 200 && str_starts_with($raw, 'Name,') && (int) $crDb->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'people_export'")->fetchColumn() >= 1);
    [$code, $j] = $crHttp('creg_revoke', ['Authorization: Bearer ' . ADMIN_TOKEN], ['id' => $certId, 'reason' => '']);
    ck('api: a revoke without a reason is 422', $code === 422 && ($j['code'] ?? '') === 'reason');
    [$code, $j] = $crHttp('cert_issue', ['Authorization: Bearer ' . ADMIN_TOKEN], ['course' => $slug, 'user_id' => $not]);
    ck('api: the old roster issue button now needs a reason too', $code === 422);
    [$code, , $raw] = $crHttp('creg_file&id=' . $certId . '&format=png', [$adCookie]);
    ck('api: staff download a certificate as PNG', $code === 200 && str_starts_with($raw, "\x89PNG"));
    [$code, , $raw] = $crHttp('creg_file&id=' . $certId . '&format=pdf', [$adCookie]);
    ck('api: …and as PDF', $code === 200 && str_starts_with($raw, '%PDF'));
}
if (is_resource($crProc)) { proc_terminate($crProc); proc_close($crProc); }
@unlink($crLog);
putenv($crKeep === false ? 'AV_ADMIN_TOKEN' : 'AV_ADMIN_TOKEN=' . $crKeep);
