<?php
/**
 * testimonials/submit.php — send a testimony to Afrovanguard or to someone on the People page (ADR 0040).
 *
 *   POST multipart/form-data (or JSON) { target: org|person, team_id, name, email, line, relation,
 *        body, rating, consent, hp, av_ms, turnstile } [+ photo] → { ok, status, message } | { ok:false, error }
 *
 * Spam protection, in order: same-origin, POST only, 6 an hour per visitor, a daily cap per
 * profile (15) and for Afrovanguard (60), then FormGuard in lib/Testimonials.php (honeypot,
 * block list, rate limits per IP and email, Turnstile when the site has a key, spam score,
 * automatic blocks), then the AI read, which blocks adverts and spam. Every rule lives in
 * lib/Testimonials.php::submit; this file only reads the request and answers.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') json_out(['ok' => false, 'error' => 'Use POST.'], 405);
require_same_origin();
if (!av_rate_ok('testimony', 6, 3600)) json_out(['ok' => false, 'error' => 'Several testimonies came from here in the last hour. Try again later.'], 429);

$ct = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
if (str_contains($ct, 'application/json')) {
    $in = json_decode((string) file_get_contents('php://input', false, null, 0, 32768), true);
    $in = is_array($in) ? $in : [];
} else {
    $in = $_POST;
}
$in['ms'] = $in['av_ms'] ?? ($in['ms'] ?? null);
$in['hp'] = (string) ($in['company'] ?? ($in['hp'] ?? ''));   /* the honeypot: a field people never see */
$in['turnstile'] = (string) ($in['cf-turnstile-response'] ?? ($in['turnstile'] ?? ''));
/* A flood aimed at one profile (or at Afrovanguard) stops here, whoever sends it. */
$capKey = ($in['target'] ?? 'org') === 'person' ? 'p' . (int) ($in['team_id'] ?? 0) : 'org';
if (!av_rate_ok_for('testimony_t', $capKey, $capKey === 'org' ? 60 : 15, 86400)) json_out(['ok' => false, 'error' => 'Many testimonies came in here today. Please try again tomorrow.'], 429);
$in['consent'] = !empty($in['consent']) && $in['consent'] !== '0' && $in['consent'] !== 'false';
$file = isset($_FILES['photo']) && is_array($_FILES['photo']) ? $_FILES['photo'] : null;

$r = Testimonials::submit($in, $file);
if (empty($r['ok'])) json_out(['ok' => false, 'error' => $r['error']], match ((string) ($r['code'] ?? '')) {
    'limited' => 429, 'not_found' => 404, 'closed', 'own_record' => 403, 'duplicate' => 409, 'upload' => 502, default => 422,
});
json_out(['ok' => true, 'status' => $r['status'], 'message' => $r['message']]);
