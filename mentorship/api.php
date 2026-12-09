<?php
/**
 * mentorship/api.php — JSON API for the Afrovanguard mentor network.
 *
 *   GET  ?action=mentors                 → accepting mentors (signed in)
 *   GET  ?action=mine                    → my mentorships (as mentee + as mentor)
 *   POST ?action=become {headline,bio,focus,capacity,accepting}  (org members)
 *   POST ?action=request {mentor_id,message}                     (signed in)
 *   POST ?action=respond {id, accept}                            (the mentor)
 *   POST ?action=end     {id}                                    (either party)
 *   POST ?action=session {id, title, when, notes}                (the mentor)
 *
 *   Circles of Influence (ADR 0013; a place in a circle is a mentorship):
 *   GET  ?action=circles                → circles open to me, my circle, circles I lead
 *   POST ?action=circle_open    {name, level, focus, meets, about}  (approved mentors)
 *   POST ?action=circle_ask     {circle_id, note}                   (signed in)
 *   POST ?action=circle_respond {id, accept}                        (the Lead)
 *   POST ?action=circle_leave   {reason}                            (the member)
 *   POST ?action=circle_remove  {circle_id, member_id, reason}      (the Lead)
 *   POST ?action=circle_pairs   {circle_id, pairs:{uid:pair_no}}    (the Lead)
 *   POST ?action=circle_close   {circle_id, reason}                 (the Lead)
 *   POST ?action=circle_move_request {reason}                       (the member; staff only see the reason)
 *
 *   Influence Sessions (lib/CircleSessions.php, COI Phase 2):
 *   GET  ?action=circle_sessions&circle_id=  → sessions, roll, subjects   (the Lead)
 *   POST ?action=cs_schedule   {circle_id, when, subject_id, dilemma, duration_min, meet_url} (the Lead)
 *   POST ?action=cs_cancel     {id}                                (the Lead)
 *   POST ?action=cs_attendance {id, marks:{uid:'attended'|'missed'}} (the Lead)
 *   POST ?action=cs_commit     {id, member_id, title}              (the member or the Lead)
 *   POST ?action=cs_checkin    {commitment_id, note}               (an accountability partner)
 *
 *   Territories and the Influence Journal (lib/InfluenceJournal.php, COI Phase 4, ADR 0016):
 *   GET  ?action=journal&territory=          → my entries, my territories, my commitments
 *   GET  ?action=journal_member&member_id=   → what that member shared with me (their Lead now)
 *   POST ?action=territories_set   {territories:[...]}              (the member)
 *   POST ?action=commitment_tag    {commitment_id, territory}       (the member, or their Lead for a circle commitment)
 *   POST ?action=journal_write     {kind, body, territory, commitment_id, consent}
 *   POST ?action=journal_update    {id, kind?, body?, territory?, commitment_id?, consent?}  (the author)
 *   POST ?action=journal_delete    {id}                              (the author)
 *
 *   Influence Reports, written together (lib/InfluenceReports.php, COI Phase 5, ADR 0017):
 *   GET  ?action=report&id=                  → the report as I may see it (member, Lead, partner)
 *   POST ?action=report_start   {circle_id, session_id}             (the Lead)
 *   POST ?action=report_member  {id, reflection?, values?}          (the member)
 *   POST ?action=report_lead    {id, assessment?, values?, recommendation?} (the Lead)
 *   POST ?action=report_witness {id, body}                          (an accountability partner)
 *   POST ?action=report_comment {id, body}                          (member or Lead)
 *   POST ?action=report_correct {id, body}                          (the member, in review)
 *   POST ?action=report_resolve {thread_id, note}                   (the Lead)
 *   POST ?action=report_send    {id}                                (the Lead)
 *   POST ?action=report_agree   {id}                                (the member)
 *
 *   Lead feedback and circle concerns (lib/LeadFeedback.php, COI Phase 6, ADR 0018):
 *   GET  ?action=lead_feedback               → my form for the open session, or why not
 *   POST ?action=lead_feedback_give  {answers: {statement: yes|mostly|not_yet}, comment?}  (a circle member)
 *   GET  ?action=lead_feedback_results       → totals for the Lead, released only after the window, from 3 or more
 *   POST ?action=circle_concern      {category, facts, named?, anonymous?, contact?}  (a circle member; to the safeguarding desk, the Lead named)
 *   POST ?action=lp_nominate         {member_id, statement}          (the member's own Circle Lead; COI Phase 7, ADR 0019)
 *   POST ?action=lp_withdraw         {id, note?}                      (the Lead, before it reaches the committee)
 *   POST ?action=lp_review           {id, verdict: support|not_yet, note}  (the named independent reviewer only)
 *
 * The mentor portal's own actions are grouped at the end of the switch; they
 * all answer with an HTTP status that matches, so the browser can tell a
 * refusal from a save without reading the body.
 *
 * Reads + writes require a signed-in account (LmsAuth). Becoming a mentor
 * requires Afrovanguard membership. Writes are same-origin + rate limited.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') { http_response_code(204); exit; }

/**
 * The portal's JS sends the token as `X-CSRF`; the quiz posts it as a form
 * field because it must work with JavaScript off. Accept either, and say
 * plainly when there is no signing key rather than rejecting every save on an
 * installation with no APP_KEY and no way for the mentor to tell why.
 */
function mentor_csrf_require(): void
{
    if (av_secret() === '') {
        static $warned = false;
        if (!$warned) { $warned = true; error_log('[mentorship] APP_KEY is not set: portal writes fall back to same-origin only. Set APP_KEY to a long random string.'); }
        return;
    }
    $t = (string) ($_SERVER['HTTP_X_CSRF'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf'] ?? '');
    if (!av_csrf_valid($t)) json_out(['ok' => false, 'error' => 'This page has been open a while — reload and try again.'], 403);
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string) ($_GET['action'] ?? 'mentors');
$body = [];
if ($method === 'POST') { $body = json_decode(file_get_contents('php://input') ?: '', true) ?: $_POST; }

$u = LmsAuth::user();
if (!$u) json_out(['ok' => false, 'error' => 'Please sign in.'], 401);
$uid = (int) $u['id'];

try {
    switch ($action) {
        case 'mentors':
            json_out(['ok' => true, 'mentors' => Mentorship::availableMentors($uid)]);

        case 'mine':
            json_out([
                'ok'        => true,
                'is_mentor' => Mentorship::isMentor($uid),
                'profile'   => Mentorship::profile($uid),
                'as_mentee' => Mentorship::myMentors($uid),
                'as_mentor' => Mentorship::isMentor($uid) ? Mentorship::myMentees($uid) : [],
            ]);

        case 'become':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            if (!LmsAuth::isOrgMember($u)) json_out(['ok' => false, 'error' => 'Mentoring is for Afrovanguard members. Sign in with your @' . (defined('AV_ORG_DOMAIN') ? AV_ORG_DOMAIN : 'afrovanguard.org.ng') . ' account.'], 403);
            json_out(Mentorship::becomeMentor($uid, is_array($body) ? $body : []));

        case 'request':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            if (!av_rate_ok('mentor_request', 12, 900)) json_out(['ok' => false, 'error' => 'Too many requests — give it a moment.'], 429);
            json_out(Mentorship::request($uid, (int) ($body['mentor_id'] ?? 0), (string) ($body['message'] ?? '')));

        case 'respond':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            json_out(Mentorship::respond($uid, (int) ($body['id'] ?? 0), !empty($body['accept'])));

        case 'end':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            json_out(Mentorship::end($uid, (int) ($body['id'] ?? 0)));

        case 'session':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            json_out(Mentorship::addSession($uid, (int) ($body['id'] ?? 0), (string) ($body['title'] ?? ''), (string) ($body['when'] ?? ''), (string) ($body['notes'] ?? ''), (string) ($body['meet_url'] ?? ''), (int) ($body['duration_min'] ?? 60), (string) ($body['type'] ?? 'checkin')));

        case 'outcome':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            json_out(Mentorship::recordOutcome($uid, (int) ($body['session_id'] ?? 0), (string) ($body['outcome'] ?? '')));

        case 'attend':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            json_out(Mentorship::markAttendance($uid, (int) ($body['session_id'] ?? 0), (string) ($body['status'] ?? ''), (int) ($body['duration_min'] ?? 0)));

        case 'meet':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            json_out(Mentorship::setMeetLink($uid, (int) ($body['session_id'] ?? 0), (string) ($body['meet_url'] ?? '')));

        /* ── Triggered from the portal: open the Meet link + auto-log start/end ── */
        case 'meet_start':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            if (!av_rate_ok('meet_start_' . $uid, 30, 600)) json_out(['ok' => false, 'error' => 'Slow down a moment.'], 429);
            json_out(Mentorship::startMeeting($uid, (int) ($body['session_id'] ?? 0)));

        case 'meet_ping':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            json_out(Mentorship::pingMeeting($uid, (int) ($body['session_id'] ?? 0)));

        case 'meet_end':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            json_out(Mentorship::endMeeting($uid, (int) ($body['session_id'] ?? 0)));

        case 'meet_state':
            json_out(Mentorship::meetingState($uid, (int) ($_GET['session_id'] ?? $body['session_id'] ?? 0)));

        case 'transcript':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            json_out(Mentorship::attachTranscript($uid, (int) ($body['session_id'] ?? 0), (string) ($body['url'] ?? '')));

        /* ── Session minutes and the AI notetaker ──
           Either party may do any of these. A mentee is as entitled to a record
           of what was agreed — and as entitled to take the notetaker out of the
           room — as their mentor is. */
        case 'session_transcript':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            json_out(Mentorship::saveSessionTranscript(
                $uid, (int) ($body['session_id'] ?? 0), (string) ($body['text'] ?? ''), 'paste'
            ));

        case 'session_minutes': {
            $m = Mentorship::sessionMinutes($uid, (int) ($_GET['session_id'] ?? $body['session_id'] ?? 0));
            if (!$m) json_out(['ok' => false, 'error' => 'No minutes for that session.'], 404);
            json_out(['ok' => true, 'minutes' => $m]);
        }

        case 'session_add_bot':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            json_out(Mentorship::inviteSessionBot($uid, (int) ($body['session_id'] ?? 0)));

        case 'session_remove_bot':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            json_out(Mentorship::removeSessionBot($uid, (int) ($body['session_id'] ?? 0)));

        /* ══ THE MENTOR PORTAL ════════════════════════════════════════════
           Every one of these is a WRITE by a mentor against a pairing whose
           id arrived in the request body. MentorPortal re-checks ownership on
           each one — including each id inside a bulk action — so an edited id
           gets "not your mentee", not somebody else's. */
        case 'goals': case 'goal-add': case 'goal-edit': case 'goal-status': case 'goal-remove':
        case 'close-step': case 'close': case 'plan':
        case 'session-create': case 'session-edit': case 'session-log': case 'session-missed': case 'session-unlog':
        case 'message': case 'values': case 'checkin': case 'reflect-reply': case 'reflect-unreply':
        case 'request-accept': case 'request-decline': case 'request-undecline':
        case 'profile': case 'concern': case 'ack': case 'support':
        case 'bulk': case 'bulk-undo': case 'quiz': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            mentor_csrf_require();
            if (!Mentorship::isMentor($uid)) json_out(['ok' => false, 'error' => 'You do not have a mentor profile.'], 403);
            if (!av_rate_ok('mentor_write_' . $uid, 240, 600)) json_out(['ok' => false, 'error' => 'That is a lot of saving at once. Give it a moment.'], 429);

            /* The Values form posts seven `level[key]` and seven
               `evidence[key]` fields. The browser serialises a FormData to a
               FLAT object, so they arrive as literal keys like
               "level[diligence]" rather than nested arrays — which PHP would
               have nested for itself had the body been form-encoded. Expanded
               here, once, rather than teaching one view to read a shape no
               other view uses. */
            foreach ($body as $k => $val) {
                if (!is_string($k) || !preg_match('/^([a-z_]+)\[([a-z0-9_-]+)\]$/i', $k, $m)) continue;
                $body[$m[1]] = ($body[$m[1]] ?? []);
                if (is_array($body[$m[1]])) $body[$m[1]][$m[2]] = $val;
                unset($body[$k]);
            }

            $portal = new MentorPortal($uid);
            $pid = (int) ($body['pairing_id'] ?? 0);

            /** Answer with a status that matches the answer. */
            $out = static function (array $r, int $bad = 422): void {
                json_out($r, empty($r['ok']) ? ($r['error'] ?? '') === 'Not your mentee.' ? 403 : $bad : 200);
            };

            switch ($action) {
                case 'goals':
                    $out($portal->saveGoals($pid, (string) ($body['goals'] ?? '')));

                case 'goal-add':
                    $out($portal->addGoal($pid, (string) ($body['title'] ?? ''),
                                          (string) ($body['measure'] ?? ''), (string) ($body['due'] ?? '')));

                case 'goal-edit':
                    $out($portal->editGoal($pid, (int) ($body['goal_id'] ?? 0), (string) ($body['title'] ?? ''),
                                           (string) ($body['measure'] ?? ''), (string) ($body['due'] ?? '')));

                case 'goal-status':
                    $out($portal->setGoalStatus($pid, (int) ($body['goal_id'] ?? 0), (string) ($body['status'] ?? '')));

                case 'goal-remove':
                    $out($portal->removeGoal($pid, (int) ($body['goal_id'] ?? 0)));

                case 'close-step':
                    $out($portal->closeStep($pid, (string) ($body['step'] ?? ''), !empty($body['on']) && $body['on'] !== 'false'));

                case 'close':
                    $out($portal->closePairing($pid));

                case 'plan': {
                    $lines = $portal->planLines($pid);
                    if (!$lines) json_out(['ok' => false, 'error' => 'Not your mentee.'], 403);
                    json_out(['ok' => true, 'lines' => $lines]);
                }

                case 'session-create': {
                    // One dialog serves both the single and the group case; a
                    // group session is the same write, repeated and checked.
                    $ids = array_filter(array_map('intval', explode(',', (string) ($body['group_ids'] ?? ''))));
                    $targets = $ids ?: [$pid];
                    $made = 0; $failed = [];
                    foreach (array_slice($targets, 0, 100) as $t) {
                        $r = $portal->createSession($t, (string) ($body['type'] ?? 'checkin'), (string) ($body['when'] ?? ''),
                                                    (int) ($body['minutes'] ?? 60), (string) ($body['agenda'] ?? ''));
                        if (!empty($r['ok'])) $made++; else $failed[] = $t;
                    }
                    $out(['ok' => $made > 0, 'made' => $made, 'failed' => $failed, 'error' => $made ? '' : 'None of those could be scheduled.']);
                }

                case 'session-log':
                    $out($portal->logSession((int) ($body['session_id'] ?? 0), (int) ($body['minutes'] ?? 60),
                                                 (array) ($body['topics'] ?? []), (string) ($body['mood'] ?? ''),
                                                 (string) ($body['outcome'] ?? '')));

                case 'session-edit':
                    $out($portal->editSession((int) ($body['session_id'] ?? 0), $body));

                case 'session-missed':
                    $out($portal->markMissed((int) ($body['session_id'] ?? 0)));

                case 'session-unlog':
                    $out($portal->unlogSession((int) ($body['session_id'] ?? 0)));

                case 'message':
                    $out($portal->sendMessage($pid, (string) ($body['body'] ?? '')));

                case 'values':
                    $out($portal->saveValues($pid, (array) ($body['level'] ?? []), (array) ($body['evidence'] ?? []), (array) ($body['challenge'] ?? [])));

                case 'checkin':
                    $out($portal->saveCheckin((int) ($body['checkin_id'] ?? 0), $pid,
                                                  (int) ($body['q0'] ?? -1), (int) ($body['q1'] ?? -1), (int) ($body['q2'] ?? -1)));

                case 'reflect-reply':
                    $out($portal->replyToReflection((int) ($body['entry_id'] ?? 0), (string) ($body['reply'] ?? '')));

                case 'reflect-unreply':
                    $out($portal->unreplyToReflection((int) ($body['entry_id'] ?? 0)));

                case 'request-accept':
                    $out($portal->acceptRequest((int) ($body['id'] ?? 0)));

                case 'request-decline':
                    $out($portal->declineRequest((int) ($body['id'] ?? 0)));

                case 'request-undecline':
                    $out($portal->undeclineRequest((int) ($body['id'] ?? 0), (string) ($body['token'] ?? '')));

                case 'profile':
                    $out($portal->saveProfile($body));

                case 'concern':
                    $out($portal->reportConcern((string) ($body['category'] ?? ''), (string) ($body['facts'] ?? ''), $pid, !empty($body['anonymous'])));

                case 'ack':
                    $out($portal->acknowledgeNote((int) ($body['id'] ?? 0)));

                case 'support': {
                    // Straight to the coordinator inbox, with the topic the
                    // mentor picked so it can be routed without being read first.
                    $topic = mb_substr(trim(strip_tags((string) ($body['topic'] ?? 'Support'))), 0, 160);
                    $text  = mb_substr(trim(strip_tags((string) ($body['body'] ?? ''))), 0, 4000);
                    if ($text === '') json_out(['ok' => false, 'error' => 'Write what you need.'], 422);
                    av_emit_event('mentor.support', ['mentor_id' => $uid, 'topic' => $topic, 'body' => $text]);
                    error_log('[mentor support] #' . $uid . ' · ' . $topic . ' · ' . $text);
                    json_out(['ok' => true]);
                }

                case 'bulk':
                    json_out($portal->bulk((string) ($body['action'] ?? ''), (array) ($body['ids'] ?? []), (string) ($body['body'] ?? '')));

                case 'bulk-undo':
                    $out($portal->bulkUndo((string) ($body['token'] ?? '')));

                case 'quiz': {
                    // The quiz posts as a form, so it answers with a redirect
                    // rather than JSON: it must work with JavaScript off.
                    $key = preg_replace('/[^a-z]/', '', (string) ($body['key'] ?? ''));
                    $r = $portal->recordAttempt($key, (array) ($body['a'] ?? []));
                    if (empty($r['ok'])) json_out($r, 422);
                    $to = '/mentorship/mentor/?v=module&key=' . rawurlencode($key) . '&score=' . (int) $r['score'] . ($r['passed'] ? '&passed=1' : '');
                    if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) json_out($r);
                    header('Location: ' . $to, true, 303);
                    exit;
                }
            }
            json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
        }

        /* ── Circles of Influence (lib/Circles.php, ADR 0013) ── */
        case 'circles':
            json_out(['ok' => true, 'circles' => Circles::findFor($uid), 'mine' => Circles::mine($uid), 'led' => Circles::led($uid)]);

        case 'circle_open':
        case 'circle_ask':
        case 'circle_respond':
        case 'circle_leave':
        case 'circle_remove':
        case 'circle_pairs':
        case 'circle_close':
        case 'circle_move_request': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            if (!av_rate_ok('circle_' . $uid, 40, 900)) json_out(['ok' => false, 'error' => 'Too many changes at once. Wait a few minutes, then try again.'], 429);
            $cid = (int) ($body['circle_id'] ?? 0);
            $r = match ($action) {
                'circle_open'    => Circles::open($uid, is_array($body) ? $body : []),
                'circle_ask'     => Circles::ask($uid, $cid, (string) ($body['note'] ?? '')),
                'circle_respond' => Circles::respond($uid, (int) ($body['id'] ?? 0), !empty($body['accept'])),
                'circle_leave'   => Circles::leave($uid, (string) ($body['reason'] ?? '')),
                'circle_remove'  => Circles::remove($uid, $cid, (int) ($body['member_id'] ?? 0), (string) ($body['reason'] ?? '')),
                'circle_pairs'   => Circles::setPairs($uid, $cid, array_map('intval', (array) ($body['pairs'] ?? []))),
                'circle_close'   => Circles::close($uid, $cid, (string) ($body['reason'] ?? '')),
                'circle_move_request' => Circles::requestMove($uid, (string) ($body['reason'] ?? '')),
            };
            json_out($r, empty($r['ok']) ? 422 : 200);
        }

        /* ── Influence Sessions (lib/CircleSessions.php) ── */
        case 'circle_sessions': {
            $c = Circles::get((int) ($_GET['circle_id'] ?? 0));
            if (!$c || (int) $c['lead_id'] !== $uid) json_out(['ok' => false, 'error' => 'Not your circle.'], 403);
            json_out(['ok' => true, 'sessions' => CircleSessions::forCircle((int) $c['id']), 'subjects' => CircleSessions::subjects(), 'agenda' => CircleSessions::AGENDA]);
        }

        case 'cs_schedule':
        case 'cs_cancel':
        case 'cs_attendance':
        case 'cs_commit':
        case 'cs_checkin': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            if (!av_rate_ok('csess_' . $uid, 60, 900)) json_out(['ok' => false, 'error' => 'Too many changes at once. Wait a few minutes, then try again.'], 429);
            $b = is_array($body) ? $body : [];
            $id = (int) ($b['id'] ?? 0);
            $r = match ($action) {
                'cs_schedule'   => CircleSessions::schedule($uid, (int) ($b['circle_id'] ?? 0), $b),
                'cs_cancel'     => CircleSessions::cancel($uid, $id),
                'cs_attendance' => CircleSessions::markAttendance($uid, $id, (array) ($b['marks'] ?? [])),
                'cs_commit'     => CircleSessions::commit($uid, $id, (int) ($b['member_id'] ?? 0), (string) ($b['title'] ?? ''), isset($b['territory']) ? (string) $b['territory'] : null),
                'cs_checkin'    => CircleSessions::checkIn($uid, (int) ($b['commitment_id'] ?? 0), (string) ($b['note'] ?? '')),
            };
            json_out($r, empty($r['ok']) ? 422 : 200);
        }

        /* ── Territories and the Influence Journal (lib/InfluenceJournal.php) ── */
        case 'journal': {
            $mine = [];
            foreach (Commitments::forMember($uid, 'open', 50) as $c) $mine[] = ['id' => (int) $c['id'], 'title' => (string) $c['title'], 'due' => substr((string) $c['due'], 0, 10), 'territory' => (string) ($c['territory'] ?? '')];
            json_out(['ok' => true, 'entries' => InfluenceJournal::mine($uid, (string) ($_GET['territory'] ?? '')),
                      'territories' => InfluenceJournal::territoriesOf($uid), 'all_territories' => InfluenceJournal::TERRITORIES,
                      'commitments' => $mine, 'has_lead' => InfluenceJournal::leadOf($uid) > 0]);
        }

        case 'journal_member': {
            $rows = InfluenceJournal::forLead($uid, (int) ($_GET['member_id'] ?? 0));
            if ($rows === null) json_out(['ok' => false, 'error' => 'You can only read the journal of a member in a circle you lead.'], 403);
            json_out(['ok' => true, 'entries' => $rows]);
        }

        case 'territories_set':
        case 'commitment_tag':
        case 'journal_write':
        case 'journal_update':
        case 'journal_delete': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            if (!av_rate_ok('journal_' . $uid, 60, 900)) json_out(['ok' => false, 'error' => 'Too many changes at once. Wait a few minutes, then try again.'], 429);
            $b = is_array($body) ? $body : [];
            $r = match ($action) {
                'territories_set' => InfluenceJournal::setTerritories($uid, (array) ($b['territories'] ?? [])),
                'commitment_tag'  => InfluenceJournal::tagCommitment($uid, (int) ($b['commitment_id'] ?? 0), (string) ($b['territory'] ?? '')),
                'journal_write'   => InfluenceJournal::write($uid, $b),
                'journal_update'  => InfluenceJournal::update($uid, (int) ($b['id'] ?? 0), array_intersect_key($b, array_flip(['kind', 'body', 'territory', 'commitment_id', 'consent']))),
                'journal_delete'  => InfluenceJournal::delete($uid, (int) ($b['id'] ?? 0)),
            };
            json_out($r, empty($r['ok']) ? 422 : 200);
        }

        /* ── Influence Reports (lib/InfluenceReports.php) ── */
        case 'report': {
            $v = InfluenceReports::view((int) ($_GET['id'] ?? 0), $uid);
            if (!$v) json_out(['ok' => false, 'error' => 'That report was not found.'], 404);
            json_out(['ok' => true, 'report' => $v]);
        }

        case 'report_start':
        case 'report_member':
        case 'report_lead':
        case 'report_witness':
        case 'report_comment':
        case 'report_correct':
        case 'report_resolve':
        case 'report_send':
        case 'report_agree': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            if (!av_rate_ok('ireport_' . $uid, 80, 900)) json_out(['ok' => false, 'error' => 'Too many changes at once. Wait a few minutes, then try again.'], 429);
            $b = is_array($body) ? $body : [];
            $id = (int) ($b['id'] ?? 0);
            $pick = fn (array $keys) => array_intersect_key($b, array_flip($keys));
            $r = match ($action) {
                'report_start'   => InfluenceReports::openForCircle($uid, (int) ($b['circle_id'] ?? 0), (string) ($b['session_id'] ?? '')),
                'report_member'  => InfluenceReports::saveMember($uid, $id, $pick(['reflection', 'values'])),
                'report_lead'    => InfluenceReports::saveLead($uid, $id, $pick(['assessment', 'values', 'recommendation'])),
                'report_witness' => InfluenceReports::saveWitness($uid, $id, (string) ($b['body'] ?? '')),
                'report_comment' => InfluenceReports::comment($uid, $id, (string) ($b['body'] ?? '')),
                'report_correct' => InfluenceReports::correct($uid, $id, (string) ($b['body'] ?? '')),
                'report_resolve' => InfluenceReports::resolve($uid, (int) ($b['thread_id'] ?? 0), (string) ($b['note'] ?? '')),
                'report_send'    => InfluenceReports::send($uid, $id),
                'report_agree'   => InfluenceReports::agree($uid, $id),
            };
            json_out($r, empty($r['ok']) ? 422 : 200);
        }

        case 'lead_feedback':
            json_out(['ok' => true] + LeadFeedback::mine($uid));

        case 'lead_feedback_results':
            json_out(['ok' => true, 'sessions' => LeadFeedback::forLead($uid), 'min' => LeadFeedback::MIN_MEMBERS]);

        case 'lead_feedback_give':
        case 'circle_concern': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            if (!av_rate_ok('leadfb_' . $uid, 20, 900)) json_out(['ok' => false, 'error' => 'Too many tries. Wait a few minutes, then try again.'], 429);
            $b = is_array($body) ? $body : [];
            $r = $action === 'lead_feedback_give'
                ? LeadFeedback::give($uid, is_array($b['answers'] ?? null) ? $b['answers'] : [], (string) ($b['comment'] ?? ''))
                : LeadFeedback::concern($uid, $b);
            json_out($r, empty($r['ok']) ? 422 : 200);
        }

        /* The promotion path (lib/LeadershipPath.php, ADR 0019). */
        case 'lp_nominate':
        case 'lp_withdraw':
        case 'lp_review': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            if (!av_rate_ok('lpath_' . $uid, 20, 900)) json_out(['ok' => false, 'error' => 'Too many tries. Wait a few minutes, then try again.'], 429);
            $b = is_array($body) ? $body : [];
            $r = match ($action) {
                'lp_nominate' => LeadershipPath::nominate($uid, (int) ($b['member_id'] ?? 0), (string) ($b['statement'] ?? '')),
                'lp_withdraw' => LeadershipPath::withdraw($uid, (int) ($b['id'] ?? 0), (string) ($b['note'] ?? '')),
                'lp_review'   => LeadershipPath::review($uid, (int) ($b['id'] ?? 0), (string) ($b['verdict'] ?? ''), (string) ($b['note'] ?? '')),
            };
            json_out($r, empty($r['ok']) ? 422 : 200);
        }

        default:
            json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
    }
} catch (Throwable $e) {
    error_log('[mentorship api] ' . $e->getMessage());
    json_out(['ok' => false, 'error' => av_is_prod() ? 'Server error.' : ('Server error: ' . $e->getMessage())], 500);
}
