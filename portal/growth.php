<?php
/**
 * portal/growth.php — JSON API for "My growth": a member's own goals for the year,
 * their availability and skills, and the roles they hold (ADR 0060).
 *
 *   GET  ?action=load                         → { ok, aspirations, details, roles, status, options }
 *   POST ?action=add     {text, category?, share, target_on?, done_when?, year?}  → { ok, id, steps }  (ADR 0133: area and deadline optional)
 *   POST ?action=update  {id, text, category, share, target_on, done_when}       → { ok }
 *   POST ?action=checkin {id, how: on_track|stuck|help, note?}                   → { ok, told }  (help tells their mentors and circle lead)
 *   POST ?action=step_add {id, title, date}                                      → { ok, id }
 *   POST ?action=step_remove {id}                                                → { ok }
 *   POST ?action=review  {id, progress, status}          → { ok }
 *   POST ?action=details {education, days[], hours, mode, history, birthday_show,
 *                         skills[], interests[], consent, consent_version,
 *                         vision, qualifications, strengths[], develop[],
 *                         business_name, business_sector, business_about, business_listed}  → { ok, details }  (ADR 0125)
 *   POST ?action=clear                                   → { ok }  (erase the details)
 *   POST ?action=plan    {id}                            → { ok, steps }   (GoalCoach, ADR 0086)
 *   POST ?action=step    {id, done}                      → { ok }
 *   POST ?action=step_move {id, date}                    → { ok }
 *   POST ?action=pick_role {role}                        → { ok, role }    (MemberPicks, ADR 0086)
 *   POST ?action=pick_project {project}                  → { ok, project }
 *   POST ?action=idea    {title, summary}                → { ok, id }
 *
 * Only the signed-in member's own rows, ever: there is no id of another person
 * to pass. Writes are same-origin + CSRF + rate-limited.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

$u = LmsAuth::user();
if (!$u) json_out(['ok' => false, 'error' => 'Please sign in.'], 401);
if (!LmsAuth::isOrgMember($u)) json_out(['ok' => false, 'error' => 'This is for Afrovanguard members.'], 403);
$uid = (int) $u['id'];

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string) ($_GET['action'] ?? 'load');
$body = $method === 'POST' ? (json_decode(file_get_contents('php://input') ?: '', true) ?: []) : [];
if ($method === 'POST') av_require_write($uid, 'growth', 40);
elseif ($action !== 'load') json_out(['ok' => false, 'error' => 'POST required.'], 405);

$code = static fn(array $r): int => $r['ok'] ? 200 : match ((string) ($r['code'] ?? '')) { 'not_found' => 404, 'consent' => 409, 'locked', 'too_soon', 'limit' => 409, default => 422 };

try {
    switch ($action) {
        case 'load':
            json_out(['ok' => true,
                'aspirations' => array_map(static fn($a) => $a + ['steps' => GoalCoach::steps($uid, (int) $a['id'])], Aspirations::mine($uid)),
                'picks' => MemberPicks::forMember($uid),
                'pick_options' => [
                    'roles' => array_map(static fn($r) => ['key' => $r['key'], 'title' => $r['title'], 'section' => $r['section_label'], 'duties' => $r['duties']], MemberPicks::roleChoices()),
                    'projects' => array_map(static fn($p) => ['id' => $p['id'], 'name' => $p['name']], MemberPicks::projectChoices()),
                ],
                'details' => MemberDetails::of($uid),
                'completeness' => MemberDetails::completeness($uid),
                'roles' => array_map(static fn($a) => array_intersect_key($a, array_flip(['id', 'title', 'kind_label', 'department_label', 'project_name', 'reports_to_name', 'duties', 'starts_on', 'ends_on'])), Appointments::forUser($uid)),
                'status' => MemberStatus::label(MemberStatus::of($uid)),
                'options' => [
                    'categories' => Aspirations::CATEGORIES, 'statuses' => Aspirations::STATUSES, 'per_year' => Aspirations::PER_YEAR,
                    'skills' => MemberDetails::SKILLS, 'skills_max' => MemberDetails::SKILLS_MAX, 'interests_max' => MemberDetails::INTERESTS_MAX,
                    'strengths' => MemberDetails::STRENGTHS, 'strengths_max' => MemberDetails::STRENGTHS_MAX, 'develop_max' => MemberDetails::DEVELOP_MAX,
                    'sectors' => MemberDetails::SECTORS,
                    'hours' => MemberDetails::HOURS, 'modes' => MemberDetails::MODES, 'birthday_show' => MemberDetails::BIRTHDAY_SHOW,
                    'consent_version' => MemberDetails::CONSENT_VERSION, 'consent_text' => MemberDetails::CONSENT_TEXT,
                    'year' => Aspirations::planningYear(),
                    'examples' => Aspirations::EXAMPLES, 'max_steps' => GoalCoach::MAX_STEPS,
                    'today' => class_exists('Engage') ? Engage::hqToday() : gmdate('Y-m-d'),
                ]]);
        case 'add':
            $r = Aspirations::add($uid, $body);
            if ($r['ok']) $r['steps'] = GoalCoach::plan($uid, (int) $r['id'])['steps'] ?? [];
            json_out($r, $code($r));
        case 'plan':    $r = GoalCoach::plan($uid, (int) ($body['id'] ?? 0)); json_out($r, $code($r));
        case 'step':    $r = GoalCoach::tick($uid, (int) ($body['id'] ?? 0), !empty($body['done'])); json_out($r, $code($r));
        case 'checkin': $r = Aspirations::checkIn($uid, (int) ($body['id'] ?? 0), (string) ($body['how'] ?? ''), (string) ($body['note'] ?? '')); json_out($r, $code($r));
        case 'step_add': $r = GoalCoach::addStep($uid, (int) ($body['id'] ?? 0), (string) ($body['title'] ?? ''), (string) ($body['date'] ?? '')); json_out($r, $code($r));
        case 'step_remove': $r = GoalCoach::removeStep($uid, (int) ($body['id'] ?? 0)); json_out($r, $code($r));
        case 'step_move': $r = GoalCoach::move($uid, (int) ($body['id'] ?? 0), (string) ($body['date'] ?? '')); json_out($r, $code($r));
        case 'pick_role': $r = MemberPicks::pickRole($uid, (string) ($body['role'] ?? '')); json_out($r, $code($r));
        case 'pick_project': $r = MemberPicks::pickProject($uid, (int) ($body['project'] ?? 0)); json_out($r, $code($r));
        case 'idea':    $r = MemberPicks::proposeIdea($uid, $body); json_out($r, $code($r));
        case 'update':  $r = Aspirations::update($uid, (int) ($body['id'] ?? 0), $body); json_out($r, $code($r));
        case 'review':  $r = Aspirations::review($uid, (int) ($body['id'] ?? 0), (string) ($body['progress'] ?? ''), (string) ($body['status'] ?? 'open')); json_out($r, $code($r));
        case 'details': $r = MemberDetails::save($uid, $body); json_out($r, $code($r));
        case 'clear':   json_out(MemberDetails::clear($uid));
    }
    json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
} catch (Throwable $e) {
    error_log('[growth] ' . $e->getMessage());
    json_out(['ok' => false, 'error' => 'Something went wrong. Try again.'], 500);
}
