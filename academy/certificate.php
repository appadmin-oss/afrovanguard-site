<?php
/**
 * academy/certificate.php — branded completion certificate (PNG).
 *   /academy/<course>/certificate   (requires sign-in and a PASS: every item
 *   done, every graded item passed, the course's pass mark reached)
 *
 * Before the certificate is first drawn the learner confirms, once, the exact
 * name to print (lib/CertRegister::confirmName). A revoked certificate is not
 * served: the page says, in general terms, that the Academy has withdrawn it.
 * Runbook: docs/academy/people-and-certificates.md.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once __DIR__ . '/_cert.php';
require_once AV_ROOT . '/lib/partials.php';

$slug = preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($_GET['course'] ?? '')));
$ac = new AcademyRepository();
$lms = new LmsRepository();
$course = $slug ? $ac->bySlug($slug) : null;
$user = LmsAuth::user();

if (!$course) { require_once AV_ROOT . '/lib/errors.php'; av_error_render(404); return; }
if (!$user) { header('Location: ' . academy_url($slug . '/learn')); return; }

/* A page of our own around the two things that are not a picture. */
$avcPage = static function (string $title, callable $body) use ($slug): void {
    render_head(['title' => $title . ' — Afrovanguard Academy', 'desc' => $title, 'canonical' => academy_url($slug . '/certificate'),
                 'og_kind' => 'website', 'robots' => 'noindex', 'css' => ['/academy/academy.css'], 'body_class' => 'academy']);
    render_nav('academy');
    echo '<main id="main" tabindex="-1"><div class="container avv-wrap">';
    $body();
    echo '<p class="avv-back"><a href="' . e(academy_url($slug . '/')) . '">← Back to the course</a></p></div></main>';
    render_footer();
};

/* Withdrawn: say so, without the reason (that is staff-only), and how to ask. */
$row = $lms->certificateRow((int) $user['id'], (int) $course['id']);
if (CertRegister::isRevoked($row)) {
    if (!headers_sent()) http_response_code(410);
    header('Cache-Control: no-store');
    $avcPage('Certificate withdrawn', static function () use ($course, $row): void {
        echo '<span class="diary-eyebrow" style="justify-content:center">Certificate</span>'
           . '<h1 class="avv-h1">This certificate has been withdrawn</h1>'
           . '<div class="enroll-card avv-card" role="status"><p>The Academy withdrew your certificate for <strong>' . e((string) $course['title']) . '</strong>'
           . ($row['revoked_at'] ? ' on ' . e(date('j F Y', strtotime((string) $row['revoked_at'] . ' UTC'))) : '') . ', so it can no longer be downloaded, and anyone checking its serial number is told it was revoked.</p>'
           . '<p class="avv-muted">If you think this is a mistake, or would like to know why, write to the Academy at <a href="mailto:academy@afrovanguard.org.ng">academy@afrovanguard.org.ng</a> and quote the serial number <span class="av-num">' . e((string) $row['serial']) . '</span>.</p></div>';
    });
    return;
}

$cert = $lms->issueCertificate((int) $user['id'], (int) $course['id']);
/* Not earned yet: the grades page says exactly what is left, which a 403 does not. */
if (!$cert) {
    /* Phase 3: course work done, presentation still to pass — the presentation page says what is next. */
    if (PanelReview::enabled((int) $course['id']) && $lms->courseworkMet((int) $user['id'], (int) $course['id'])) { header('Location: ' . PanelReview::learnerUrl($slug)); return; }
    header('Location: ' . academy_url($slug . '/grades')); return;
}

/* Confirm the name to print — once, before the certificate is first drawn. */
$err = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!av_csrf_valid((string) ($_POST['csrf'] ?? ''))) $err = 'This form expired. Please check your name and confirm again.';
    elseif (empty($_POST['agree'])) $err = 'Tick the box to confirm the name is exactly right.';
    else {
        $r = CertRegister::confirmName((int) $cert['id'], (int) $user['id'], (string) ($_POST['printed_name'] ?? ''));
        /* Back to this same address (it differs between the Academy host and /academy/ on the main site). */
        $self = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: academy_url($slug . '/certificate'));
        if (!empty($r['ok']) || ($r['code'] ?? '') === 'already') { header('Location: ' . $self, true, 303); return; }
        $err = (string) ($r['error'] ?? 'Could not save your name.');
    }
}
if ((string) ($cert['name_confirmed_at'] ?? '') === '') {
    header('Cache-Control: no-store');
    $prefill = (string) ($_POST['printed_name'] ?? $user['name']);
    $avcPage('Confirm the name on your certificate', static function () use ($course, $prefill, $err): void {
        echo '<span class="diary-eyebrow" style="justify-content:center">Your certificate</span>'
           . '<h1 class="avv-h1">Confirm the name on your certificate</h1>'
           . '<p class="avv-muted">Congratulations on completing <strong>' . e((string) $course['title']) . '</strong>. Your certificate will carry your name exactly as you type it here — spelling, capitals, accents and order.</p>'
           . '<form method="post" class="avv-form">'   /* posts to this same address */
           . '<input type="hidden" name="csrf" value="' . e(av_csrf_token()) . '">'
           . '<label for="cert-name" class="avv-label">Name to print</label>'
           . '<p id="cert-name-hint" class="avv-hint">Your full name as you want it to appear, for example as on your ID.</p>'
           . ($err !== '' ? '<p id="cert-name-err" class="avv-err" role="alert">' . e($err) . '</p>' : '')
           . '<div class="avv-row"><input id="cert-name" name="printed_name" value="' . e($prefill) . '" maxlength="' . CertRegister::NAME_MAX . '" autocomplete="name" required'
           . ' aria-describedby="cert-name-hint cert-name-warn' . ($err !== '' ? ' cert-name-err' : '') . '"' . ($err !== '' ? ' aria-invalid="true"' : '') . '></div>'
           . '<p id="cert-name-warn" class="avv-hint"><strong>This cannot be changed later without contacting the Academy.</strong></p>'
           . '<p><label><input type="checkbox" name="agree" value="1" required> This name is exactly right</label></p>'
           . '<div class="avv-row"><button class="btn btn-primary" type="submit">Confirm and get my certificate</button></div>'
           . '</form>';
    });
    return;
}

$content = CertRegister::content($cert);
$name = CertRegister::printedName($cert, (string) $user['name']);

// ?format=txt is the plain-text version (what a host without GD serves anyway).
if (($_GET['format'] ?? '') === 'txt') {
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Certificate ' . $cert['serial'] . ' — ' . $name . ' — ' . $course['title'] . ($content['grade_line'] !== '' ? ' — ' . $content['grade_line'] : '');
    return;
}
avac_cert_png($name, 'course', (string) $course['title'], (string) $cert['issued_at'], (string) $cert['serial'], 'afrovanguard-certificate-' . $slug . '.png',
    $content['grade_line'], ['hours' => $content['hours_line'], 'outcomes' => $content['outcomes']]);
