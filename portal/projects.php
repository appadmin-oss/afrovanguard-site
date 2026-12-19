<?php
/**
 * portal/projects.php — projects members run, from the portal (lib/WorkProjects.php,
 * lib/FaceMatch.php, ADR 0028).
 *
 *   GET                       → { ok, projects, parents, statuses, faces:{on, may, consent} }
 *   GET  ?id=N                → { ok, project } one project, as this member may see it
 *   GET  ?find=text           → { ok, members } active members by name, to tag
 *   POST ?action=create       JSON { title, kind, summary, parent_id, starts_on, ends_on, location }
 *   POST ?action=update       JSON { id, …, status }                    a lead
 *   POST ?action=tag          JSON { id, user_id, role }                a lead
 *   POST ?action=untag        JSON { id, user_id }                      a lead, or themselves
 *   POST ?action=evidence     multipart { id, kind, file | url, caption } people involved
 *   POST ?action=evidence_remove JSON { evidence_id }                    who added it, or a lead
 *   POST ?action=report       JSON { id, report_id?, title, body, period_on } people involved
 *   POST ?action=report_publish | report_remove JSON { report_id }
 *   POST ?action=faces        JSON { evidence_id, faces:[{box, descriptor}] } a photo read in the browser
 *   POST ?action=face_confirm JSON { face_id, user_id? }  · face_reject { face_id } · face_not_me { face_id }
 *   POST ?action=face_on      JSON { descriptors:[…], agree:true }      · face_off
 *
 * Signed-in org members and volunteers only; every POST carries the CSRF token and is
 * rate-limited. Who may do what is decided in lib/, never here.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$u = LmsAuth::user();
if (!$u) json_out(['ok' => false, 'error' => 'Please sign in.'], 401);
$uid = (int) $u['id'];
$pdo = Database::pdo();
WorkProjects::ensure();
if (!WorkProjects::allowed($u)) json_out(['ok' => false, 'error' => 'Projects are for Afrovanguard members and volunteers.'], 403);
$today = gmdate('Y-m-d');
$out = static function (array $r): void { json_out($r, !empty($r['ok']) ? 200 : WorkProjects::status($r)); };

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    if (isset($_GET['find'])) {
        if (!av_rate_ok('proj_find_' . $uid, 60, 300)) json_out(['ok' => false, 'error' => 'Too many searches. Wait a few minutes.'], 429);
        json_out(['ok' => true, 'members' => WorkProjects::findMembers($pdo, (string) $_GET['find'])]);
    }
    if (isset($_GET['id'])) {
        $d = WorkProjects::detail($pdo, (int) $_GET['id'], $uid);
        if (!$d) json_out(['ok' => false, 'error' => 'That project is not there, or is archived.'], 404);
        /* The public record (ADR 0042): where it stands, what is missing, which evidence is shown. */
        $pubPid = (int) $_GET['id'];
        $pubState = PublicProjects::state($pdo, $pubPid);
        $d['public'] = ['state' => $pubState['state'], 'label' => PublicProjects::STATES[$pubState['state']] ?? 'Not published', 'note' => (string) ($pubState['note'] ?? ''),
            'ready' => PublicProjects::readiness($pdo, $pubPid), 'url' => PublicProjects::url($pubPid, (string) $d['title']),
            'shown' => PublicProjects::shownIds($pdo, $pubPid), 'is_lead' => WorkProjects::role($pdo, $pubPid, $uid) === 'lead'];
        json_out(['ok' => true, 'project' => $d]);
    }
    $minor = FaceMatch::minor($pdo, $uid, $today);
    json_out(['ok' => true, 'projects' => WorkProjects::listFor($pdo, $uid), 'parents' => WorkProjects::parents(), 'statuses' => WorkProjects::STATUSES,
        'faces' => ['on' => FaceMatch::enrolled($pdo, $uid), 'may' => !$minor, 'consent' => FaceMatch::CONSENT, 'status' => FaceMatch::statusFor($pdo, $uid)]]);
}

av_csrf_require();
$action = (string) ($_GET['action'] ?? '');
/* Uploads and face reads cost more: their own, smaller, budgets. */
$budget = match ($action) { 'evidence' => [40, 3600], 'faces' => [60, 3600], 'face_on', 'face_off' => [10, 3600], default => [120, 3600] };
if (!av_rate_ok('proj_' . $action . '_' . $uid, $budget[0], $budget[1])) json_out(['ok' => false, 'error' => 'That is a lot in a short time. Try again later.'], 429);

$in = $action === 'evidence' ? $_POST : (json_decode((string) file_get_contents('php://input'), true) ?: []);
if (!is_array($in)) $in = [];
$id = (int) ($in['id'] ?? 0);

switch ($action) {
    case 'create':          $out(WorkProjects::create($pdo, $uid, $in));
    case 'update':          $out(WorkProjects::update($pdo, $id, $uid, $in));
    case 'tag':             $out(WorkProjects::tag($pdo, $id, $uid, (int) ($in['user_id'] ?? 0), (string) ($in['role'] ?? 'member')));
    case 'untag':           $out(WorkProjects::untag($pdo, $id, $uid, (int) ($in['user_id'] ?? 0)));
    case 'evidence':        $out(WorkProjects::addEvidence($pdo, $id, $uid, (string) ($in['kind'] ?? ''), $_FILES['file'] ?? null, (string) ($in['url'] ?? ''), (string) ($in['caption'] ?? '')));
    case 'evidence_remove': $out(WorkProjects::removeEvidence($pdo, (int) ($in['evidence_id'] ?? 0), $uid));
    case 'report':          $out(WorkProjects::saveReport($pdo, $id, $uid, ['id' => (int) ($in['report_id'] ?? 0)] + $in));
    case 'report_publish':  $out(WorkProjects::publishReport($pdo, (int) ($in['report_id'] ?? 0), $uid));
    case 'report_remove':   $out(WorkProjects::removeReport($pdo, (int) ($in['report_id'] ?? 0), $uid));
    case 'event':           $out(ProjectActivity::saveEvent($pdo, $id, $uid, $in));
    case 'event_remove':    $out(ProjectActivity::removeEvent($pdo, (int) ($in['event_id'] ?? 0), $uid));
    case 'partner':         $out(ProjectActivity::savePartner($pdo, $id, $uid, $in));
    case 'partner_remove':  $out(ProjectActivity::removePartner($pdo, (int) ($in['partner_id'] ?? 0), $uid));
    case 'faces':           $out(FaceMatch::analyse($pdo, (int) ($in['evidence_id'] ?? 0), $uid, is_array($in['faces'] ?? null) ? $in['faces'] : [], $today));
    case 'face_confirm':    $out(FaceMatch::confirm($pdo, (int) ($in['face_id'] ?? 0), $uid, (int) ($in['user_id'] ?? 0), $today));
    case 'face_reject':     $out(FaceMatch::reject($pdo, (int) ($in['face_id'] ?? 0), $uid));
    case 'face_not_me':     $out(FaceMatch::notMe($pdo, (int) ($in['face_id'] ?? 0), $uid));
    case 'face_on':         $out(FaceMatch::enrol($pdo, $uid, is_array($in['descriptors'] ?? null) ? $in['descriptors'] : [], ($in['agree'] ?? false) === true, $today));
    case 'publish_ask':     $out(PublicProjects::ask($pdo, $id, $uid));
    case 'evidence_public': $out(PublicProjects::showEvidence($pdo, (int) ($in['evidence_id'] ?? 0), $uid, ($in['show'] ?? false) === true, ($in['consent'] ?? false) === true, ($in['guardian'] ?? false) === true));
    case 'face_off':        $out(FaceMatch::withdraw($pdo, $uid));
}
json_out(['ok' => false, 'error' => 'Unknown action.'], 422);
