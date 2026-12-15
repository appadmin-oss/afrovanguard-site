<?php
/**
 * portal/people-listing.php — am I on the public People page?
 *
 *   GET                 → { ok, known, listed, at, wording }
 *   POST ?action=on     → { ok, listed:true }   consent recorded
 *   POST ?action=off    → { ok, listed:false }  consent cleared
 *   POST ?action=socials (JSON { li, tw, ig, fb, tt, yt, web, email }) → { ok, socials }
 *                         their own social links on their profile (av_team_set_socials)
 *   POST ?action=bio (JSON { bio }) → { ok, bio }  their own bio, plain text (av_team_set_bio)
 *   POST ?action=bio_draft (JSON { notes }) → { ok, draft }  an AI first draft of their bio from
 *                         their own profile (lib/ProfileAi.php, ADR 0025). Saves nothing.
 *   POST ?action=details (JSON { profession, tagline, location, photo: keep|card|none }) → { ok, … }  their
 *                         own profession, tagline, location and photo (ProfileAdmin::saveOwn, ADR 0027, 0029)
 *   POST ?action=picture_add (multipart: picture, caption) → { ok, … }  a picture on their own profile
 *   POST ?action=picture_remove (JSON { id }) → { ok, … }  off their own profile (lib/ProfileGallery.php, ADR 0029)
 *   POST ?action=remove  → { ok, … }  "Remove my profile": off the page, and what they wrote
 *                         cleared (ProfileAdmin::removeOwn). Their name and post stay with the Studio.
 *   POST ?action=testimony_hide | testimony_show (JSON { id }) → { ok, testimonies }  hide a testimony
 *                         about them from their own profile, or show it again (lib/Testimonials.php, ADR 0039).
 *                         They never publish one: that is the AI's or staff's call.
 *   POST ?action=activity_show | activity_hide → { ok, activity }  their tasks,
 *                         projects and timeline on their profile (lib/PersonRecord.php)
 *
 * Their own listing only: the address comes from the session, never from
 * the request, so nobody can publish or unpublish anybody else.
 *
 * WHY THIS EXISTS. The directory sync used to insert every organisation
 * account into the public team list as ACTIVE, so holding a work address
 * published your name and photograph on /people with nobody asked and
 * nobody told. The sync inserts hidden now; this is the door somebody
 * walks through to say yes, and the one they walk back through.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/people.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$u = LmsAuth::user();
if (!$u) json_out(['ok' => false, 'error' => 'Please sign in.'], 401);

$email = strtolower(trim((string) ($u['email'] ?? '')));
if ($email === '') json_out(['ok' => false, 'error' => 'Your account has no email address.'], 422);

$pdo = Database::pdo();
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method !== 'POST') {
    /* csrf: the profile page's editor (people/profile-edit.js) has no form of its own to carry one. */
    json_out(['ok' => true, 'csrf' => av_csrf_token(), 'testimonies' => Testimonials::ownList($email)] + av_team_listing_state($pdo, $email));
}

av_csrf_require();

$action = (string) ($_GET['action'] ?? '');
if (!in_array($action, ['on', 'off', 'activity_show', 'activity_hide', 'socials', 'bio', 'bio_draft', 'details', 'remove', 'picture_add', 'picture_remove', 'testimony_hide', 'testimony_show'], true)) json_out(['ok' => false, 'error' => 'Choose on, off, socials, bio, bio_draft, details, remove, picture_add, picture_remove, testimony_hide, testimony_show, activity_show or activity_hide.'], 422);

if ($action === 'testimony_hide' || $action === 'testimony_show') {
    $tin = json_decode((string) file_get_contents('php://input'), true);
    $r = Testimonials::hideOwn($email, (int) ($tin['id'] ?? 0), $action === 'testimony_hide');
    json_out($r + ['testimonies' => Testimonials::ownList($email)], $r['ok'] ? 200 : 404);
}

if ($action === 'picture_add' || $action === 'picture_remove') {
    if (!av_rate_ok('ppl_pic_' . $email, 30, 3600)) json_out(['ok' => false, 'error' => 'You have changed your pictures several times in the last hour. Try again later.'], 429);
    if ($action === 'picture_add') {
        $r = ProfileGallery::addOwn($pdo, $email, $_FILES['picture'] ?? null, (string) ($_POST['caption'] ?? ''));
    } else {
        $in = json_decode((string) file_get_contents('php://input'), true);
        $r = ProfileGallery::removeOwn($pdo, $email, (int) (is_array($in) ? ($in['id'] ?? 0) : 0));
    }
    if (empty($r['ok'])) json_out($r, ProfileAdmin::status($r));
    json_out(['ok' => true] + av_team_listing_state($pdo, $email));
}

if ($action === 'details' || $action === 'remove') {
    if (!av_rate_ok('ppl_' . $action . '_' . $email, 20, 3600)) json_out(['ok' => false, 'error' => 'You have saved several times in the last hour. Try again later.'], 429);
    $in = json_decode((string) file_get_contents('php://input'), true);
    $r = $action === 'details' ? ProfileAdmin::saveOwn($pdo, $email, is_array($in) ? $in : []) : ProfileAdmin::removeOwn($pdo, $email);
    if (empty($r['ok'])) json_out($r, ProfileAdmin::status($r));
    json_out(['ok' => true] + av_team_listing_state($pdo, $email));
}

if ($action === 'bio_draft') {
    /* Each draft is a paid AI call: a few an hour is plenty for one person. */
    if (!av_rate_ok('ppl_biodraft_' . $email, 6, 3600)) json_out(['ok' => false, 'error' => 'You have asked for several drafts in the last hour. Edit the last one, or try again later.'], 429);
    $in = json_decode((string) file_get_contents('php://input'), true);
    $r = ProfileAi::draftBio($pdo, $u, (string) (is_array($in) ? ($in['notes'] ?? '') : ''));
    if (empty($r['ok'])) json_out(['ok' => false, 'error' => $r['error']], (int) ($r['status'] ?? 422));
    json_out(['ok' => true, 'draft' => $r['draft']]);
}

if ($action === 'bio') {
    if (!av_rate_ok('ppl_bio_' . $email, 20, 3600)) json_out(['ok' => false, 'error' => 'You have saved several times in the last hour. Try again later.'], 429);
    $in = json_decode((string) file_get_contents('php://input'), true);
    $r = av_team_set_bio($pdo, $email, (string) (is_array($in) ? ($in['bio'] ?? '') : ''));
    if (empty($r['ok'])) json_out($r, 422);
    AdminAudit::log('people', 'bio_set', $email, $r['bio'] === '' ? 'Cleared their bio' : 'Updated their bio (' . mb_strlen($r['bio']) . ' characters)');
    json_out(['ok' => true] + av_team_listing_state($pdo, $email));
}

if ($action === 'socials') {
    if (!av_rate_ok('ppl_socials_' . $email, 20, 3600)) json_out(['ok' => false, 'error' => 'You have saved several times in the last hour. Try again later.'], 429);
    $in = json_decode((string) file_get_contents('php://input'), true);
    $r = av_team_set_socials($pdo, $email, is_array($in) ? $in : []);
    if (empty($r['ok'])) json_out($r, 422);
    AdminAudit::log('people', 'socials_set', $email, 'Updated their social links: ' . (implode(', ', array_keys($r['socials'])) ?: 'none'));
    json_out(['ok' => true] + av_team_listing_state($pdo, $email));
}

if ($action === 'activity_show' || $action === 'activity_hide') {
    $show = $action === 'activity_show';
    if (!av_team_set_activity($pdo, $email, $show)) json_out(['ok' => false, 'error' => 'You are not in the team directory yet. It fills in overnight — try tomorrow.'], 404);
    AdminAudit::log('people', $show ? 'activity_show' : 'activity_hide', $email, $show ? 'Shows their activity on their profile' : 'Hid their activity from their profile');
    json_out(['ok' => true] + av_team_listing_state($pdo, $email));
}

if ($action === 'on') {
    if (!av_team_opt_in($pdo, $email)) {
        /* No row means the directory sync has not seen them. Said plainly
           rather than as a failure: there is nothing wrong with them. */
        json_out(['ok' => false, 'error' => 'You are not in the team directory yet. It fills in overnight — try tomorrow.'], 404);
    }
    AdminAudit::log('people', 'listing_opt_in', $email, 'Agreed to appear on the public People page');
    json_out(['ok' => true, 'listed' => true] + av_team_listing_state($pdo, $email));
}

av_team_opt_out($pdo, $email);
AdminAudit::log('people', 'listing_opt_out', $email, 'Taken off the public People page at their request');
json_out(['ok' => true, 'listed' => false] + av_team_listing_state($pdo, $email));
