<?php
/**
 * admin/api.php — authenticated Studio API (Diary + Academy).
 *
 * Auth: a signed httpOnly session cookie (preferred) or a Bearer admin
 * token (break-glass). State-changing requests under cookie auth must also
 * send a valid X-CSRF-Token header.
 *
 *   POST ?action=login   {token}      → set session cookie, return CSRF
 *   POST ?action=logout                → clear session
 *   GET  ?action=session               → auth state + fresh CSRF + flags
 *
 *   GET  ?action=list|get|categories|articles|enrollments
 *   POST ?action=save|delete|upload
 *   GET  ?action=ac_list|ac_get|ac_categories
 *   POST ?action=ac_save|ac_delete
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/Cloudinary.php';
require_once AV_ROOT . '/lib/Embeds.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') { http_response_code(204); exit; }
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string) ($_GET['action'] ?? '');
$isUpload = $action === 'upload';
$body = [];
if ($method === 'POST' && !$isUpload) { $body = json_decode(file_get_contents('php://input') ?: '', true) ?: $_POST; }

try {
    // Guarantee the default Super Admin exists before the login/session probe
    // (idempotent + fingerprint-guarded → one cheap lookup once provisioned).
    if (in_array($action, ['login', 'session'], true) && class_exists('SuperAdmin')) {
        try { SuperAdmin::ensure(); } catch (Throwable $e) {}
    }

    // ---- Unauthenticated: login / session probe ----
    if ($action === 'login') {
        if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
        if (!av_rate_ok('admin_login', 8, 900)) json_out(['ok' => false, 'error' => 'Too many attempts. Try again later.'], 429);
        if (!av_admin_token_configured()) json_out(['ok' => false, 'error' => 'Admin isn’t configured. Set AV_ADMIN_TOKEN (a random string, 32+ characters — e.g. php -r "echo bin2hex(random_bytes(32));") via .htaccess SetEnv or config.php, then reload.'], 503);
        $tok = (string) ($body['token'] ?? '');
        if ($tok === '' || !hash_equals((string) ADMIN_TOKEN, $tok)) {
            try { (new LmsRepository())->audit('admin_login_failed', '', 'bad token'); } catch (Throwable $e) {}
            json_out(['ok' => false, 'error' => 'Invalid token.'], 401);
        }
        av_admin_cookie_issue();   // token sign-in → superadmin
        try { (new LmsRepository())->audit('admin_login', '', 'token sign-in'); } catch (Throwable $e) {}
        json_out(['ok' => true, 'csrf' => av_csrf_token(), 'cloudinary' => Cloudinary::configured(), 'role' => 'superadmin']);
    }
    if ($action === 'logout') {
        if (av_admin_cookie_valid()) { try { (new LmsRepository())->audit('admin_logout'); } catch (Throwable $e) {} }
        av_admin_cookie_clear(); json_out(['ok' => true]);
    }
    if ($action === 'session') {
        /* `current` is the role they HOLD; `role` is the role they may ACT
           with, which is '' until the second factor is passed. The Studio
           needs both: one says "you are not an admin", the other says "you
           are, and you have not finished signing in". */
        $held = AdminRoles::current();     // '' | editor | admin | superadmin (bridges member-admins)
        $role = av_admin_role();
        $mfa = AdminMfa::status(AdminRoles::email(), $held, AdminRoles::mfaPassed());
        json_out(['ok' => $role !== '', 'csrf' => $held !== '' ? av_csrf_token() : '',
                  'cloudinary' => Cloudinary::configured(), 'role' => $role, 'held' => $held, 'mfa' => $mfa, 'caps' => AdminRoles::currentCaps()]);
    }

    /* ── The second factor (lib/AdminMfa) ──
       These two run BEFORE require_admin, because the session they run on is
       exactly the one that has the role and not the factor. They stand on the
       role itself (AdminRoles::current), same-origin and CSRF, and they are
       the only actions that do. */
    if ($action === 'mfa_setup' || $action === 'mfa_verify') {
        if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
        $held = AdminRoles::current();
        if ($held === '') json_out(['ok' => false, 'error' => 'Unauthorized.'], 401);
        $who = AdminRoles::email();
        if ($who === '') json_out(['ok' => false, 'error' => 'A second factor belongs to an account. Sign in to the site first.'], 400);
        if (!av_admin_bearer_ok()) av_csrf_require();
        if ($action === 'mfa_setup') {
            /* The enrolment itself is rate-limited: it is the one call that
               mints a credential, and it refuses a second one anyway. */
            if (!av_rate_ok('admin_mfa_setup', 5, 900)) json_out(['ok' => false, 'error' => 'Too many attempts. Try again later.'], 429);
            $r = AdminMfa::enrol($who, $held);
            json_out($r, !empty($r['ok']) ? 200 : 409);
        }
        $r = AdminMfa::verify($who, (string) ($body['code'] ?? ''));
        if (!empty($r['ok'])) AdminRoles::markMfaPassed();
        json_out($r + ['role' => av_admin_role(), 'csrf' => av_csrf_token()],
                 !empty($r['ok']) ? 200 : (($r['code'] ?? '') === 'too_many_attempts' ? 429 : 401));
    }

    // ---- Everything else requires admin ----
    require_admin();
    // CSRF for state-changing requests under cookie auth (Bearer is itself a secret).
    $writing = in_array($action, ['save', 'delete', 'upload', 'ac_save', 'ac_delete', 'ac_team_add', 'ac_team_role', 'ac_team_remove', 'ac_team_invite_resend', 'ac_team_invite_revoke', 'mod_save', 'mod_delete', 'mod_approve', 'mod_reject', 'lesson_save', 'lesson_delete', 'team_save', 'team_delete', 'team_visibility', 'cel_save', 'cel_delete', 'art_save', 'art_delete', 'mem_save', 'mem_create', 'comm_save', 'comm_delete', 'wh_save', 'wh_delete', 'wh_test', 'wh_run', 'wh_rotate', 'wh_resume', 'wh_retry', 'auth_policy_save', 'apptoken_create', 'apptoken_revoke', 'mail_test', 'mail_gas_check', 'guide_ask', 'purge_demo',
        'mod_reorder', 'lesson_reorder', 'ac_duplicate', 'ac_status', 'roster_enrol', 'roster_unenrol', 'roster_reset', 'cert_issue', 'cert_revoke', 'diary_import_wp',
        'circles_place', 'circles_move', 'circles_move_close', 'circles_form', 'circles_hand_over', 'coi_register_load', 'reports_resolve', 'leadfb_moderate', 'mentorship_approve', 'mentorship_decline', 'mentorship_add', 'mentorship_assign', 'mentorship_reassign', 'mentorship_set_status', 'mentorship_cohort_create', 'mentorship_cohort_status', 'activity_undo',
        'admin_add', 'admin_remove', 'db_test', 'db_migrate', 'brand_save', 'ngv_save', 'ngv_reset', 'ngv_restore',
        'db_job_cancel', 'db_job_plan', 'db_job_begin', 'db_job_step', 'db_job_verify', 'db_switch', 'db_switch_back',
        'rules_save', 'rules_reset', 'kb_save', 'kb_delete', 'prompts_save', 'prompts_reset', 'level_recommend',
        'ai_run', 'ai_chat', 'ai_proposal_decide', 'setup_save', 'setup_test',
        'summit_resend', 'summit_resend_failed',
        'ac_grant', 'ac_revoke',
        'roster_create', 'roster_update', 'roster_import', 'roster_membership_change', 'roster_bulk', 'id_format_save', 'offline_submit', 'offline_decide', 'card_format_save', 'card_reissue', 'cards_backfill', 'member_seed', 'card_photo_measure', 'card_photo_save', 'card_photo_clear', 'card_role_save', 'ngv_intake_email'], true);
    /* Every POST is a write. The list above used to be the only definition, so
       a new action that was not added to it — promotion_review/defer/reopen,
       aiops_cron, brief_run, dc_publish/dc_remove, superadmin_reveal — was
       accepted with no CSRF token at all. The list stays for the actions that
       are named in it; the method is the backstop. */
    if ($method === 'POST') $writing = true;
    if ($writing && !av_admin_bearer_ok()) av_csrf_require();

    /* ── Structured admin levels (editor < admin < superadmin) ──
       superadmin: everything. admin: management + content + undo, but not roles,
       destructive purge or the security policy. editor: content only. */
    $role = function_exists('av_admin_role') ? av_admin_role() : 'superadmin';
    $superadminOnly = ['purge_demo',
        // Re-running the founding list touches many accounts at once (lib/MemberSeed.php).
        'member_seed', 'team_register',
        // Paystack first: only a Super Admin opens offline payment for a member (lib/OfflinePayments.php).
        'offline_exception_grant', 'offline_exception_revoke',
        /* The NGV page sets what members are charged: NgvLedger::amounts() reads the
           membership fee, the commitment fee and every plan's programme fee off it
           (docs/audits/2026-11-02-studio, S1). Fee settings are a Super Admin's. */
        'ngv_save', 'ngv_reset', 'ngv_restore',
        // Every kept version of the page, its fees and the fine amounts (lib/SettingsHistory.php).
        'ngv_history', 'ngv_revision', 'ngv_revision_restore',
        'admins_list', 'admin_add', 'admin_remove', 'admin_caps_save', 'admin_centres_save',
        // The quarterly access review (lib/AccessReview.php): a Super Admin confirms each admin.
        'access_review', 'access_attest',
        // Erasing a member is permanent: a Super Admin, held for a second one (lib/PrivacyRequests.php).
        'privacy_erase', 'superadmin_reveal', 'auth_policy_save', 'auth_policy_get',
        'db_status', 'db_test', 'db_migrate', 'brand_get', 'brand_save',
        'db_job_state', 'db_job_cancel', 'db_job_plan', 'db_job_begin', 'db_job_step', 'db_job_verify', 'db_switch', 'db_switch_back',
        // The rules ARE the organisation's constitution — they decide promotions
        // and escalations movement-wide — and the prompts steer every AI reply.
        // Both stay with the Super Admin. The knowledge base is management-level.
        'rules_get', 'rules_save', 'rules_reset', 'prompts_list', 'prompts_save', 'prompts_reset',
        // Approving a proposal WRITES a rule or a prompt, so it is gated exactly
        // as editing one directly is — the AI having suggested it changes nothing.
        'ai_proposal_decide',
        // Provider credentials. Super Admin only — these are the organisation's keys.
        'setup_get', 'setup_save', 'setup_test',
        // Redeeming a pairing code FETCHES this site's CFIS signing key.
        'setup_cfis_pair',
        // A card format decides what opens the front door.
        'card_format_save',
        // What every member is charged in dues, and from when.
        'dues_settings_save',
        // What Academy membership costs: a donation and its minimum, or a fixed price.
        'academy_membership_save',
        // …and the same figure by the Academy Studio's own form: one price, one rank (audit, 2026-12-23).
        'ac_pricing_save', 'ac_pricing_reset',
        // Clearing somebody's second factor so they can enrol afresh.
        'mfa_reset'];
    $managementOnly = [ // not available to editors
        'mem_list', 'mem_save', 'mem_create',
        // The member desk names every member, their phone and their birthday.
        'roster_overview', 'roster_list', 'roster_get', 'roster_create', 'roster_update', 'roster_import', 'roster_import_runs', 'roster_import_undo', 'roster_duplicates',
        'roster_membership', 'roster_membership_change', 'dues_settings', 'dues_owing', 'academy_membership', 'roster_ids', 'roster_bulk', 'roster_timeline', 'id_format_save',
        'roles_list', 'role_save', 'role_delete',
        // Who works at CACENTRE day to day (lib/CacOnsite.php, ADR 0087): only they get CACENTRE work.
        'member_onsite', 'member_onsite_set',
        // Meeting diaries posted from Claude and each member's quarter (ADR 0024): names every member.
        'meetdiary_list', 'meetdiary_quarter', 'meetdiary_get',
        // Reference letters (ADR 0036): the record names a member's CPI, tasks and hours, and a letter speaks for the organisation.
        'ref_find', 'ref_record', 'ref_issue', 'ref_list', 'ref_get', 'ref_revoke',
        // The document register behind verify.afrovanguard.org.ng (lib/VerifyHub, ADR 0038).
        'vdoc_list', 'vdoc_register', 'vdoc_withdraw', 'vdoc_check',
        // Testimonies and the homepage wall (lib/Testimonials, ADR 0040): writers' emails, and what speaks for the organisation.
        // Partnership enquiries (lib/Partnerships, ADR 0048): organisations' contacts and what we answer for the organisation.
        'partner_list', 'partner_take', 'partner_status', 'partner_note', 'partner_reply',
        // The people spine: appointments carry authority, and status and counts name members.
        'people_summary', 'appt_list', 'appt_create', 'appt_change', 'appt_end', 'appt_sync', 'member_alumni',
        // Cycles of Influence: forming them from members' goals (counts only) and naming coordinators.
        'people_dashboard', 'cycle_list', 'cycle_create', 'cycle_update', 'cycle_coordinator', 'cycle_invite', 'cycle_close', 'cycle_activity', 'cycle_circle_add', 'cycle_circle_remove',
        'reviews_list', 'review_decide', 'review_erase', 'wall_pictures', 'wall_picture_add', 'wall_picture_remove', 'google_reviews_test',
        // The gallery's albums and the public project records (lib/Gallery, lib/PublicProjects, ADR 0042): both speak for the organisation.
        'gallery_list', 'gallery_album_save', 'gallery_album_hide', 'gallery_photo_add', 'gallery_photo_remove',
        'project_records', 'project_record_decide', 'project_calendar', 'project_cover',
        // The hero of each expression's page (lib/ExpressionHero, ADR 0084): it speaks for the organisation.
        'expression_heroes', 'expression_hero_save', 'project_add_options', 'project_find_lead', 'project_add',
        // Reviewing and correcting a project from the Studio (lib/ProjectReview, ADR 0055): never your own.
        'project_view', 'project_staff_save', 'project_staff_event_save', 'project_staff_event_remove', 'project_staff_evidence', 'partner_logo_set',
        'member_verify_list', 'member_verify', 'member_unverify', 'member_decline',
        'centres_list', 'centre_save', 'centre_status', 'centre_delete',
        'approvals_list', 'approval_decide', 'approval_withdraw', 'member_requests_list', 'member_request_decide',
        // What members picked when joining (ADR 0086): names members, and confirming makes an appointment or a placement.
        // Members' needs and offers are checked in the same list before members see them (ADR 0127).
        'member_picks', 'member_pick_decide',
        // Who owns a queue item and by when; each queue is still gated on its own (StudioToday::canSee).
        'queue_board', 'queue_assign', 'queue_release',
        // Cover while away (lib/AccessReview.php): your own, or anybody's for a Super Admin.
        'away_list', 'away_set', 'away_end',
        // Privacy requests (lib/PrivacyRequests.php): copies, corrections, erasure. Erasing is a Super Admin's (below).
        'privacy_list', 'privacy_open', 'privacy_close', 'privacy_export', 'privacy_erase',
        // A test message costs money and reaches a phone.
        'engage_test', 'engage_wa_check', 'engage_wa_failures', 'engage_wa_usage', 'engage_wa_reach', 'engage_wa_template', 'engage_meta_list', 'engage_meta_submit_all', 'engage_meta_status',
        // Form protection (lib/FormGuard.php): blocking people and releasing held submissions.
        'fg_overview', 'fg_block', 'fg_unblock', 'fg_release', 'fg_discard',
        // Programme sessions (kept on CACENTRE): who served in each.
        'psess_list', 'psess_refresh', 'psess_report',
        // Academy learners: the roster and its CSV name and email every learner
        // (NGV youth among them); enrolment, grants and certificates change
        // their records. Content editors write courses, not people.
        'ac_roster', 'ac_export', 'ac_grants', 'ac_grant', 'ac_revoke',
        // Teaching teams decide who marks, releases grades and runs a course
        // (lib/CourseTeam) — a people decision, not content.
        'ac_team', 'ac_team_add', 'ac_team_role', 'ac_team_remove', 'ac_team_invite_resend', 'ac_team_invite_revoke',
        'roster_enrol', 'roster_unenrol', 'roster_reset', 'cert_issue', 'cert_revoke',
        // Learners & certificates (lib/AcademyPeople, lib/CertRegister; docs/academy/people-and-certificates.md):
        // every learner's progress and the certificate register are personal data and people decisions.
        'people_list', 'people_export', 'people_get', 'people_rule_grant', 'people_rule_revoke', 'people_quiz_reset', 'creg_list', 'creg_events', 'creg_issue', 'creg_revoke', 'creg_reinstate', 'creg_rename', 'creg_file',
        // Panel presentations (lib/PanelReview; docs/academy/panel-presentations.md): who presents, who judges,
        // conflicts of interest, agreed results and their release decide certificates. People decisions, not content.
        'panel_overview', 'panel_course', 'panel_settings_save', 'panel_brief', 'panel_session_save', 'panel_session_cancel',
        'panel_member_add', 'panel_member_remove', 'panel_book', 'panel_unbook', 'panel_conflict_decide',
        'panel_agree', 'panel_amend', 'panel_release', 'panel_examiner_invite', 'panel_slides',
        // Events: ours are written here; Africa GATES events are read from there.
        'sev_list', 'sev_refresh', 'sev_save', 'sev_delete',
        'roster_export', 'roster_centres', 'member_notes', 'member_note_add', 'member_note_delete', 'member_activity', 'member_message', 'member_followup_open', 'member_followup_close',
        'vol_projects', 'vol_project_save', 'vol_project_members', 'vol_unassign', 'vol_seed_import', 'vol_seed_status',
        // Offline payments name members, show their receipts and move money.
        'offline_list', 'offline_get', 'offline_evidence', 'offline_submit', 'offline_decide', 'offline_exceptions',
        // Bank-transfer gifts: donors' names and money, recorded by one admin, verified by another.
        'gifts_list', 'gifts_submit', 'gifts_decide',
        // Birthday gift withdrawals: members' bank details and their money (lib/BirthdayGifts.php, ADR 0093).
        'bday_payouts', 'bday_payout_decide',
        // Birthday wishes members send each other, held until somebody passes them on (ADR 0108).
        'bday_wishes', 'bday_wish_decide',
        // Members' own profile changes the AI could not settle: names, places and words about them (lib/ProfileReview.php, ADR 0146).
        'profile_reviews', 'profile_review_decide',
        // The holiday gift: members' addresses and phones for delivery, and the tracking (lib/HolidayGift.php, ADR 0124).
        'holiday_report', 'holiday_export', 'holiday_move',
        // The engagement board (ADR 0131) names every member with their activity: management, like the member desk.
        'engagement_board', 'engagement_export',
        // The donations ledger and donors: names, emails and what they gave.
        'donations_list', 'donations_donors', 'donations_export',
        // Attendance: the register names members; the settings are the office's times and days.
        'attendance_get',
        'card_formats', 'card_reissue', 'cards_backfill', 'card_photo_get', 'card_photo_measure', 'card_photo_save', 'card_photo_clear', 'card_role_save', 'ngv_intake', 'ngv_intake_email', 'ngv_intake_consent',
        'team_list', 'team_get', 'team_save', 'team_delete', 'team_visibility', 'team_photo', 'team_use_card_photo', 'team_picture_remove',
        // Face recognition for a member (ADR 0028): biometric templates. Management only.
        'face_enrol_member', 'face_remove_member', 'people_desk', 'face_check_member', 'team_find_account',
        'wh_list', 'wh_save', 'wh_delete', 'wh_test', 'wh_run', 'wh_rotate', 'wh_resume', 'wh_retry', 'apptoken_list', 'apptoken_create', 'apptoken_revoke',
        // The Academy membership price is what Paystack is asked to charge.
        'ac_pricing_save', 'ac_pricing_reset',
        // The homepage is the organisation's front door: editors draft it, an admin publishes.
        // Content goes live only through an admin: publishing, scheduling and approving.
        'media_delete', 'cms_publish', 'cms_schedule', 'cms_unschedule', 'cms_reject',
        'sys_health', 'mail_status', 'mail_test', 'mail_gas_check', 'subscribers', 'enrollments', 'audit_log',
        // Seat claims carry names, emails and phone numbers, and resending mail
        // on someone's behalf is a management action. Not for editors.
        'summit_list', 'summit_resend', 'summit_resend_failed', 'summit_export',
        'activity', 'activity_undo', 'audit_search', 'audit_verify', 'audit_export',
        'fin_overview', 'fin_resolve', 'fin_sweep', 'fin_pack_make', 'fin_pack', 'ngv_export',
        'mentorship_stats', 'mentorship_mentors', 'mentorship_pairings', 'mentorship_inactive', 'mentorship_cohorts',
        // Health names individuals and their attendance record, so it sits with
        // the rest of mentorship rather than being readable by an editor.
        'mentorship_health',
        // The COI dashboard names circles, Leads and their numbers; its CSV too (ADR 0154).
        'coi_dashboard', 'coi_dashboard_export',
        // Circles of Influence (COI Phase 3): the board names members, their
        // attendance and private move requests. Management, like health.
        'circles_board', 'circles_place', 'circles_move', 'circles_move_close', 'circles_form_plan', 'circles_form', 'circles_hand_over', 'coi_register_plan', 'coi_register_load',
        // Influence Reports (COI Phase 5): corrections name members and quote them.
        'reports_resolve',
        // Lead feedback (COI Phase 6): totals per Lead and comments to moderate,
        // never who wrote them. Management, like the board.
        'leadfb_moderate',
        // The brief names individuals, their attendance and their promotion
        // readiness. Same reasoning as mentorship_health.
        'brief_latest', 'brief_run',
        // The promotion queue names individuals and their readiness evidence.
        'promotion_queue', 'promotion_review', 'promotion_defer', 'promotion_reopen',
        // AI Ops reports provider keys' liveness, model spend and the escalation
        // counts — infrastructure state, and it names no members but does expose
        // which providers this deployment pays for. Management.
        'aiops', 'aiops_cron',
        'mentorship_find_users', 'mentorship_approve', 'mentorship_decline', 'mentorship_add', 'mentorship_assign',
        'mentorship_reassign', 'mentorship_set_status', 'mentorship_cohort_create', 'mentorship_cohort_status', 'mentorship_export',
        'kb_list', 'kb_save', 'kb_delete', 'level_recommend',
        // Running the bench and talking to the assistant are management-level:
        // both can FILE a proposal, which is harmless until someone approves it.
        'ai_status', 'ai_run', 'ai_chat', 'ai_proposals',
        /* These three were open to editors only because nobody listed them: the
           Studio hides Celebrations and Communities from editors, and the
           sign-in art sits on the Super Admin's Sign-in screen, but the server
           let an editor save and delete all three. Management, matching the screens. */
        'cel_list', 'cel_save', 'cel_delete', 'comm_list', 'comm_save', 'comm_delete', 'art_list', 'art_save', 'art_delete',
    ];
    /* What an editor may do, said out loud. This used to be "whatever is not in
       the two lists above", so every new action was open to editors until
       somebody remembered to list it — which is how the three above stayed open.
       Now an action in none of the three lists is refused to everybody but a
       Super Admin (and logged), and tests/studioregistry.test.php fails the
       build when an action is in none of them. */
    $editorAllowed = [
        // `today` lists only what the viewer's own role may act on (lib/StudioToday.php).
        'ping', 'dashboard', 'today', 'guide_ask',
        // The Diary: entries, categories, series, comments to publish or remove.
        'list', 'get', 'save', 'delete', 'upload', 'articles', 'categories', 'diary_series', 'diary_import_wp', 'dc_queue', 'dc_publish', 'dc_remove',
        // Site content: editors draft and submit; publishing is an admin's.
        'cms_overview', 'cms_get', 'cms_save', 'cms_discard', 'cms_submit', 'cms_restore', 'cms_compare',
        // Media.
        'media_list', 'media_start', 'media_chunk', 'media_finish', 'media_describe', 'media_edit', 'media_revert',
        // Moderation of what members wrote.
        'mod_queue', 'mod_approve', 'mod_reject', 'mod_save', 'mod_delete', 'mod_reorder',
        // The Academy: courses, curriculum, lessons, programmes — content, not people.
        'ac_list', 'ac_get', 'ac_save', 'ac_delete', 'ac_duplicate', 'ac_status', 'ac_categories', 'ac_curriculum', 'ac_overview', 'ac_search', 'ac_readiness', 'ac_a11y', 'ac_a11y_csv', 'ac_pricing',
        'outline_save', 'lesson_get', 'lesson_save', 'lesson_delete', 'lesson_duplicate', 'lesson_reorder',
        'prog_list', 'prog_get', 'prog_save', 'prog_delete',
        'ngv_get',
        // Member messages (lib/Engage.php): writing and approving declarations, finishing the digest.
        'engage_overview', 'engage_aff_add', 'engage_aff_edit', 'engage_aff_approve', 'engage_aff_retire',
        'engage_digest_build', 'engage_digest_edit', 'engage_digest_approve',
        // …lists, broadcasts (two-person), AI help, filling the queue from the library.
        'engage_more', 'engage_list_save', 'engage_list_delete', 'engage_bcast_save', 'engage_bcast_approve', 'engage_bcast_cancel',
        // …templates for the broadcast form: they only fill the form, they never send (lib/EngageTemplates.php).
        'engage_tpl_list', 'engage_tpl_save', 'engage_tpl_retire',
        'engage_ai_draft', 'engage_ai_rework', 'engage_ai_digest', 'engage_ai_schedule', 'engage_fill',
        // …campaigns: a series of broadcasts drafted whole by AI; a second person approves (lib/EngageCampaigns.php, ADR 0123).
        'engage_camp_draft', 'engage_camp_approve', 'engage_camp_cancel',
        // …a list from a description in plain words: the AI proposes rules, nothing is saved (ADR 0151).
        'engage_list_ai',
        // …how a broadcast will look on each channel, before saving: reads only (ADR 0152).
        'engage_bc_preview',
        // Daily Alignment (lib/Alignment.php): the calendar, and versions of a day's affirmation for each focus (two-person).
        'engage_align', 'engage_align_add', 'engage_align_edit', 'engage_align_approve', 'engage_align_retire', 'engage_align_draft', 'engage_align_schedule',
    ];
    $needs = in_array($action, $superadminOnly, true) ? 'superadmin'
           : (in_array($action, $editorAllowed, true) ? 'editor'
           : (in_array($action, $managementOnly, true) ? 'admin' : ''));
    /* The attendance times and days are an office's to set, from the Attendance
       screen, through the same save (so audit and undo are the same). Only those
       keys: one fine, point or other rule in the request and it needs a Super
       Admin, as every rule did. */
    if ($action === 'rules_save' && $role === 'admin') {
        $askKeys = array_keys(is_array($body['rules'] ?? null) ? $body['rules'] : []);
        if ($askKeys && !array_diff($askKeys, GateAttendance::settableBy('admin'))) $needs = 'admin';
    }
    if ($needs === '') {
        error_log('[studio] unlisted action "' . $action . '" — refused below Super Admin until it is listed');
        $needs = 'superadmin';
    }
    if ($needs === 'superadmin' && $role !== 'superadmin') {
        json_out(['ok' => false, 'error' => 'That action needs a Super Admin.'], 403);
    }
    /* An auditor reads what an admin reads and writes nothing (require_admin
       refuses its POSTs; a write named in the list above is refused here too,
       whatever its method). */
    if ($role === 'auditor' && ($writing || $method !== 'GET')) {
        json_out(['ok' => false, 'code' => 'read_only', 'error' => 'An auditor can look, not change anything.'], 403);
    }
    if ($role === 'editor' && $needs !== 'editor') {
        json_out(['ok' => false, 'error' => 'Editors can manage content only.'], 403);
    }
    /* Money is a trust granted to a person, not a role (AdminRoles::CAPS): an
       admin without it sees no donor and moves no money, however senior. A
       Super Admin holds it. One list, one refusal, for every money action. */
    $moneyOnly = ['gifts_list', 'gifts_submit', 'gifts_decide', 'donations_list', 'donations_donors', 'donations_export',
        'offline_list', 'offline_get', 'offline_evidence', 'offline_submit', 'offline_decide',
        'offline_exceptions', 'offline_exception_grant', 'offline_exception_revoke',
        // Reconcile & reports (audit L5): unapplied money, the Paystack sweep, the finance and board packs.
        'fin_overview', 'fin_resolve', 'fin_sweep', 'fin_pack_make', 'fin_pack',
        // Birthday gift payouts: members' bank details and their money (lib/BirthdayGifts.php, ADR 0093).
        'bday_payouts', 'bday_payout_decide'];
    /* The People admin (cap 'people'): the People desk, and face templates for members. */
    $peopleOnly = ['people_desk', 'face_enrol_member', 'face_remove_member', 'face_check_member'];
    if (in_array($action, $peopleOnly, true) && !AdminRoles::hasCap('people')) {
        json_out(['ok' => false, 'code' => 'needs_people', 'error' => 'This needs People access, which a Super Admin grants in Team & roles.'], 403);
    }
    if (in_array($action, $moneyOnly, true) && !AdminRoles::hasCap('money')) {
        json_out(['ok' => false, 'code' => 'needs_money', 'error' => 'This needs Money access, which a Super Admin grants in Team & roles.'], 403);
    }
    /* Money and member records are changed by a named person, never by the
       admin token, which can still sign in and manage the team (Batch L1). */
    if ($method === 'POST' && (in_array($action, $moneyOnly, true) || preg_match('/^(roster_|mem_|membership_|dues_|approval_decide$|member_request_decide$)/', $action)
        /* …and verifying, declining, cards, centres, work roles and volunteers: the break-glass
           token is nobody, so it cannot be the person who verified a member (audit, 2026-12-23). */
        || (preg_match('/^(member_|card_reissue$|card_role_save$|card_photo_|centre_|role_|vol_)/', $action) && $action !== 'member_seed'))) {
        av_named_staff_required();
    }
    /* An editor moderates what people wrote, not who they are: their addresses stay out of the queues. */
    $noEmails = static fn(array $rows): array => $role !== 'editor' ? $rows
        : array_map(static fn($r) => is_array($r) ? array_filter($r, static fn($k) => !is_string($k) || stripos($k, 'email') === false, ARRAY_FILTER_USE_KEY) : $r, $rows);

    /* Last used (audit L6): a Studio request stamps the person, at most every ten minutes. */
    if ($role !== '' && class_exists('AccessReview')) AccessReview::touch(AdminRoles::email());

    $repo = new DiaryRepository();
    $ac   = new AcademyRepository();
    $lms  = new LmsRepository();
    /* Who is acting on the member desk: their Studio level, and their own
       member id so nobody changes their own access, status or membership. */
    // The teaching team as both Studios draw it: members, pending invitations,
    // whether there is a lead, the role a new member gets, and what each role means.
    $teamState = static fn(int $cid): array => [
        'team' => CourseTeam::members($cid), 'invites' => CourseInvites::pending($cid),
        'has_lead' => CourseTeam::hasLead($cid), 'default_role' => CourseTeam::defaultRole($cid),
        'roles' => CourseTeam::ROLES, 'labels' => CourseTeam::LABELS, 'help' => CourseTeam::ROLE_HELP,
    ];
    $memberCtx = static function () use ($role): array {
        $me = class_exists('LmsAuth') ? LmsAuth::user() : null;
        return ['studio_role' => $role, 'self_id' => (int) ($me['id'] ?? 0)];
    };

    /* The member-desk writes a second person may have to approve, run one way
       whether they come straight from the screen or out of the queue. */
    $runMemberOp = static function (string $op, array $args, string $actor, array $ctx): array {
        if ($op === 'roster_bulk') return MemberRoster::bulk((array) ($args['ids'] ?? []), (string) ($args['action'] ?? ''), (array) ($args['value'] ?? []), $actor, $ctx, !empty($args['dry_run']));
        if ($op === 'roster_update') {
            $patch = array_intersect_key($args, array_flip(['name', 'email', 'phone', 'centre', 'role', 'status', 'level', 'birthday', 'joined_on', 'notes', 'work_roles', 'about', 'reason']));
            return MemberRoster::update((int) ($args['id'] ?? 0), $patch, $actor, $ctx);
        }
        return Approvals::runHeld($op, $args, $actor, $ctx);
    };
    /* One seam: an admin's sensitive member act is kept for a second person
       (lib/Approvals.php) before any screen's handler can run it. */
    /* A bulk dry run writes nothing, so it waits for nobody. */
    if ($method === 'POST' && in_array($action, ['roster_bulk', 'roster_update', 'mem_save'], true) && !($action === 'roster_bulk' && !empty($body['dry_run']))) {
        /* The older console's save is the desk's update by another door (see mem_save), so it waits the same way. */
        $op = $action === 'mem_save' ? 'roster_update' : $action;
        if ($held = Approvals::intercept($op, $body, $memberCtx(), av_admin_actor())) json_out($held, 202);
    }

    // Enterprise audit trail: record EVERY state-changing admin action centrally
    // (actor + proxy-validated client IP + action + best-effort target). This is
    // systemic — new write actions are covered automatically. mem_* self-audit
    // below with richer before/after detail, so they're excluded here.
    if ($writing && !in_array($action, ['mem_save', 'mem_create', 'roster_create', 'roster_update', 'roster_import', 'roster_membership_change', 'roster_bulk', 'offline_submit', 'offline_decide'], true)) {
        $auditTarget = (string) ($body['slug'] ?? $body['course'] ?? $body['email'] ?? $body['id'] ?? $_GET['slug'] ?? $_GET['id'] ?? '');
        if (isset($body['user_id'])) $auditTarget = trim($auditTarget . ' user#' . (int) $body['user_id']);
        $lms->audit($action, $auditTarget);
    }

    /* Every write in the content screens is a POST, so the CSRF check above
       always runs: a GET (an <img> on another site) can never publish. */
    if ($method !== 'POST' && in_array($action, ['media_start', 'media_chunk', 'media_finish', 'media_describe', 'media_edit', 'media_revert', 'media_delete',
            'cms_save', 'cms_discard', 'cms_submit', 'cms_reject', 'cms_publish', 'cms_schedule', 'cms_unschedule', 'cms_restore'], true)) {
        json_out(['ok' => false, 'error' => 'POST required.'], 405);
    }

    /* A host with no cron and a deploy that skipped `tools/migrate.php up` still gets its
       migrations: the first staff read every ten minutes runs any that are pending
       (Migrations::upIfDue, P93). Reads only, so a write never waits on it. */
    if (!$writing) { require_once AV_ROOT . '/lib/Migrations.php'; Migrations::upIfDue(); }
    /* The same for fees: while the cron is late, a staff read posts the month's
       commitment and membership charges (NgvLedger::accrueIfDue). */
    if (!$writing && class_exists('NgvLedger')) NgvLedger::accrueIfDue();

    switch ($action) {
        case 'ping':         json_out(['ok' => true, 'cloudinary' => Cloudinary::configured()]);
        case 'list':         json_out(['ok' => true, 'articles' => $repo->allForAdmin()]);
        case 'categories':   json_out(['ok' => true, 'categories' => $repo->categories()]);
        case 'diary_import_wp': {
            // Browser-based WordPress (WXR) import — no SSH needed. Admin-gated +
            // CSRF (in $writing). Reuses the same engine as the CLI tool.
            if ($method !== 'POST' || empty($_FILES['wxr'])) json_out(['ok' => false, 'error' => 'No export file uploaded.'], 400);
            $f = $_FILES['wxr'];
            if ($f['error'] !== UPLOAD_ERR_OK) json_out(['ok' => false, 'error' => 'Upload failed (PHP error code ' . $f['error'] . ' — the file may exceed the server upload limit).'], 400);
            if ($f['size'] > 25 * 1024 * 1024) json_out(['ok' => false, 'error' => 'Export file exceeds 25 MB.'], 413);
            $xml = file_get_contents($f['tmp_name']);
            if ($xml === false || $xml === '') json_out(['ok' => false, 'error' => 'Could not read the uploaded file.'], 400);
            require_once AV_ROOT . '/lib/WordpressImport.php';
            json_out(av_wordpress_import($xml, [
                'dry_run'        => (string) ($_POST['dry_run'] ?? '') === '1',
                'status'         => (string) ($_POST['status'] ?? 'as-is'),
                'include_pages'  => (string) ($_POST['include_pages'] ?? '') === '1',
            ], $repo));
        }
        case 'articles':     json_out(['ok' => true, 'articles' => array_map(fn($a) => ['slug' => $a['slug'], 'title' => $a['title']], $repo->allForAdmin())]);
        case 'diary_series': json_out(['ok' => true, 'series' => $repo->seriesList()]);
        case 'enrollments':  json_out(['ok' => true, 'enrollments' => Database::pdo()->query('SELECT * FROM enrollments ORDER BY created_at DESC LIMIT 200')->fetchAll()]);
        case 'audit_log':    json_out(['ok' => true, 'audit' => $lms->recentAudit(min(200, max(1, (int) ($_GET['limit'] ?? 120))))]);
        case 'subscribers':  json_out(['ok' => true, 'subscribers' => Database::pdo()->query('SELECT email, source, created_at FROM subscribers ORDER BY created_at DESC LIMIT 500')->fetchAll(), 'count' => (int) Database::pdo()->query('SELECT COUNT(*) FROM subscribers')->fetchColumn()]);

        // ---- People / Team directory ----
        case 'team_list':
            require_once AV_ROOT . '/lib/people.php';
            /* Each row says where it lands on the People page (AV_TEAM_STRUCTURE),
               worked out or set, and whether the public may see it at all. */
            $faceOn = FaceMatch::enrolledEmails(Database::pdo());
            /* Which profiles are linked to a member account: by email, the only link there is. */
            $accounts = array_fill_keys(array_map('strval', Database::pdo()->query("SELECT LOWER(email) FROM lms_users WHERE email <> ''")->fetchAll(PDO::FETCH_COLUMN) ?: []), true);
            json_out(['ok' => true, 'team' => array_map(static function ($r) use ($faceOn, $accounts) {
                $m = av_team_member_dict($r); $p = av_team_placement($m);
                $m['face'] = isset($faceOn[strtolower(trim((string) ($r['email'] ?? '')))]);
                $m['has_email'] = trim((string) ($r['email'] ?? '')) !== '';
                $m['linked'] = isset($accounts[strtolower(trim((string) ($r['email'] ?? '')))]);
                /* Linked but showing initials: their member-card photo, ready to use. */
                $m['card_photo'] = $m['linked'] ? ProfileAdmin::cardPhotoFor(Database::pdo(), $r) : null;
                $m['placement'] = trim(av_team_body_label($p['body']) . ($p['office'] !== '' ? ' · ' . av_team_office_label($p['body'], $p['office']) : '')) . ($p['inferred'] ? ' (from tier)' : '');
                $m['listed'] = av_team_listable($r);
                /* Who keeps it off the page (ADR 0027): the Studio, with its reason, or the member. */
                $m['held'] = trim((string) ($r['hidden_at'] ?? '')) !== '' ? (string) $r['hidden_reason'] : null;
                $m['opted_out'] = trim((string) ($r['opted_out_at'] ?? '')) !== '';
                return $m;
            }, av_team_rows(Database::pdo(), false))]);
        case 'team_get':
            require_once AV_ROOT . '/lib/people.php';
            $tp = av_team_one(Database::pdo(), (int) ($_GET['id'] ?? 0));
            if (($tp['status'] ?? '') !== 'ok') json_out(['ok' => false, 'error' => 'Not found.'], 404);
            $tr = ProfileAdmin::row(Database::pdo(), (int) ($_GET['id'] ?? 0)) ?? [];
            $fuid = PersonRecord::accountId(Database::pdo(), (string) ($tr['email'] ?? ''));
            $acct = $fuid > 0 ? WorkProjects::member(Database::pdo(), $fuid) : null;
            /* Not linked (seeded profiles often have no email): accounts with the same name, to link with one click. */
            $cands = $fuid > 0 ? [] : ProfileAdmin::findAccounts(Database::pdo(), (string) ($tr['name'] ?? ''), true);
            $face = ['account' => $fuid > 0, 'account_name' => (string) ($acct['name'] ?? ''), 'account_email' => (string) ($acct['email'] ?? ''), 'account_active' => (bool) $acct, 'candidates' => $cands, 'profile_email' => (string) ($tr['email'] ?? ''), 'minor' => $fuid > 0 && FaceMatch::minor(Database::pdo(), $fuid, gmdate('Y-m-d')),
                     'self' => $fuid > 0 && $fuid === $memberCtx()['self_id']] + ($fuid > 0 ? FaceMatch::statusFor(Database::pdo(), $fuid) : ['on' => false]);
            json_out(['ok' => true, 'member' => $tp['member'], 'phone' => ProfileAdmin::phoneOf(Database::pdo(), $tr), 'held' => trim((string) ($tr['hidden_at'] ?? '')) !== '' ? (string) $tr['hidden_reason'] : null,
                      'opted_out' => trim((string) ($tr['opted_out_at'] ?? '')) !== '', 'face' => $face + ['may' => AdminRoles::hasCap('people')],
                      /* The pictures the member added (ADR 0029): the Studio can take one down, with a reason. */
                      'pictures' => ProfileGallery::forTeam(Database::pdo(), (int) $tp['member']['id'])]);
        /* Face recognition for the member behind a profile (lib/FaceMatch.php, ADR 0028): photos are
           measured in the admin's browser; only templates arrive. Takes effect at once; never for
           the admin themselves or anyone under 18; the basis is kept and audited; the member is told. */
        case 'people_desk':
            json_out(['ok' => true] + PeopleDesk::overview(Database::pdo()));
        case 'team_find_account':
            require_once AV_ROOT . '/lib/people.php';
            /* Link a profile to a member account (ADR 0028 addendum): name search, active accounts, with the email to link by. */
            json_out(['ok' => true, 'accounts' => ProfileAdmin::findAccounts(Database::pdo(), (string) ($_GET['q'] ?? ''))]);
        case 'face_check_member': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_once AV_ROOT . '/lib/people.php';
            $tr = ProfileAdmin::row(Database::pdo(), (int) ($body['id'] ?? 0));
            if (!$tr) json_out(['ok' => false, 'error' => 'Not found.'], 404);
            $fuid = PersonRecord::accountId(Database::pdo(), (string) ($tr['email'] ?? ''));
            $ds = is_array($body['descriptors'] ?? null) ? array_slice($body['descriptors'], 0, FaceMatch::MAX_TEMPLATES) : [];
            json_out(['ok' => true, 'checks' => FaceMatch::checkFor(Database::pdo(), $fuid, $ds, gmdate('Y-m-d'))]);
        }
        case 'face_enrol_member':
        case 'face_remove_member': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_once AV_ROOT . '/lib/people.php';
            $tr = ProfileAdmin::row(Database::pdo(), (int) ($body['id'] ?? 0));
            if (!$tr) json_out(['ok' => false, 'error' => 'Not found.'], 404);
            $fuid = PersonRecord::accountId(Database::pdo(), (string) ($tr['email'] ?? ''));
            if ($fuid > 0 && $fuid === $memberCtx()['self_id']) json_out(['ok' => false, 'code' => 'own_record', 'error' => 'Turn on recognition for yourself from your portal, not here.'], 403);
            $r = $action === 'face_enrol_member'
                ? FaceMatch::enrolFor(Database::pdo(), $fuid, is_array($body['descriptors'] ?? null) ? $body['descriptors'] : [], av_admin_actor(), (string) ($body['basis'] ?? ''), gmdate('Y-m-d'))
                : FaceMatch::removeFor(Database::pdo(), $fuid, av_admin_actor());
            if ($r['ok']) $r['face'] = FaceMatch::statusFor(Database::pdo(), $fuid) + ['account' => true, 'minor' => false, 'self' => false];
            json_out($r, $r['ok'] ? 200 : (($r['code'] ?? '') === 'own_record' ? 403 : (($r['code'] ?? '') === 'no_account' ? 409 : WorkProjects::status($r))));
        }
        /* Managing profiles goes through lib/ProfileAdmin.php (ADR 0027): what is typed is
           checked, nobody manages their own profile here, hiding needs a reason the member
           is told, an admin's removal waits for a second person, and all of it is logged. */
        case 'team_save':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_once AV_ROOT . '/lib/people.php';
            $r = ProfileAdmin::save(Database::pdo(), $body, av_admin_actor());
            json_out($r, $r['ok'] ? 200 : ProfileAdmin::status($r));
        case 'team_picture_remove':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = ProfileGallery::removeAsStaff(Database::pdo(), (int) ($body['id'] ?? 0), (string) ($body['reason'] ?? ''), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : ProfileAdmin::status($r));
        case 'team_use_card_photo':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = ProfileAdmin::useCardPhoto(Database::pdo(), (int) ($body['id'] ?? 0), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : ProfileAdmin::status($r));
        case 'team_photo':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_once AV_ROOT . '/lib/people.php';
            $r = ProfileAdmin::setPhoto(Database::pdo(), (int) ($body['id'] ?? 0), (string) ($body['photo'] ?? ''), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : ProfileAdmin::status($r));
        case 'team_visibility':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_once AV_ROOT . '/lib/people.php';
            $r = ProfileAdmin::setShown(Database::pdo(), (int) ($body['id'] ?? 0), !empty($body['show']), (string) ($body['reason'] ?? ''), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : ProfileAdmin::status($r));
        case 'team_delete':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_once AV_ROOT . '/lib/people.php';
            $r = ProfileAdmin::delete(Database::pdo(), (int) ($body['id'] ?? 0), av_admin_actor(), $role, (int) $memberCtx()['self_id']);
            json_out($r, $r['ok'] ? 200 : (!empty($r['held']) ? 202 : ProfileAdmin::status($r)));

        // ---- Celebrations (custom dates + uploaded doodle art) ----
        case 'cel_list':
            require_once AV_ROOT . '/lib/celebrations.php';
            $celYear = max(2000, min(2100, (int) ($_GET['year'] ?? date('Y'))));
            json_out(['ok' => true, 'celebrations' => av_celebrations_all(Database::pdo()), 'builtins' => av_celebration_calendar(),
                'year' => $celYear, 'holidays' => av_celebration_year_for_studio(Database::pdo(), $celYear), 'builtin_keys' => av_celebration_builtin_keys()]);
        case 'cel_save':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_once AV_ROOT . '/lib/celebrations.php';
            // A built-in's override may leave the name blank: blank means "keep the calendar's own words".
            $celBuiltin = in_array(trim((string) ($body['key'] ?? '')), av_celebration_builtin_keys(), true);
            if ((!$celBuiltin && trim((string) ($body['name'] ?? '')) === '') || !preg_match('/^\d{2}-\d{2}$/', (string) ($body['md'] ?? ''))) {
                json_out(['ok' => false, 'error' => 'A name and a date (MM-DD) are required.'], 422);
            }
            json_out(['ok' => true, 'id' => av_celebrations_save(Database::pdo(), $body)]);
        case 'cel_delete':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_once AV_ROOT . '/lib/celebrations.php';
            av_celebrations_delete(Database::pdo(), (int) ($body['id'] ?? 0));
            json_out(['ok' => true]);

        // ---- Communities (Google Chat Spaces / Groups shown in the member portal) ----
        case 'comm_list':
            require_once AV_ROOT . '/lib/workspace.php';
            json_out(['ok' => true, 'communities' => av_communities_all(Database::pdo())]);
        case 'comm_save':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_once AV_ROOT . '/lib/workspace.php';
            if (trim((string) ($body['name'] ?? '')) === '') json_out(['ok' => false, 'error' => 'A name is required.'], 422);
            if (!preg_match('#^https://[^\s]+$#i', trim((string) ($body['url'] ?? '')))) json_out(['ok' => false, 'error' => 'A valid https:// link is required.'], 422);
            json_out(['ok' => true, 'id' => av_communities_save(Database::pdo(), $body)]);
        case 'comm_delete':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_once AV_ROOT . '/lib/workspace.php';
            av_communities_delete(Database::pdo(), (int) ($body['id'] ?? 0));
            json_out(['ok' => true]);

        // ---- Webhooks (outbound integrations) ----
        case 'wh_list':
            /* The secret is never listed: it is shown once, when an endpoint is added or its secret rotated. */
            json_out(['ok' => true, 'endpoints' => Webhooks::endpointsAll(), 'deliveries' => Webhooks::recentDeliveries(40, (int) ($_GET['endpoint'] ?? 0)),
                      'events' => Events::catalog(), 'pause_after' => Webhooks::PAUSE_AFTER]);
        case 'wh_save': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Webhooks::endpointSave(['id' => (int) ($body['id'] ?? 0), 'url' => (string) ($body['url'] ?? ''), 'events' => $body['events'] ?? '*', 'enabled' => !empty($body['enabled'])]);
            json_out($r, !empty($r['ok']) ? 200 : 422);
        }
        case 'wh_delete': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Webhooks::endpointDelete((int) ($body['id'] ?? 0));
            json_out($r, !empty($r['ok']) ? 200 : 404);
        }
        case 'wh_test':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            json_out(['ok' => true, 'result' => Webhooks::sendTest((int) ($body['id'] ?? 0))]);
        case 'wh_rotate': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Webhooks::rotateSecret((int) ($body['id'] ?? 0));
            json_out($r, !empty($r['ok']) ? 200 : 404);
        }
        case 'wh_resume': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Webhooks::resume((int) ($body['id'] ?? 0));
            json_out($r, !empty($r['ok']) ? 200 : 409);
        }
        case 'wh_retry':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            json_out(['ok' => true, 'result' => Webhooks::retryDelivery((int) ($body['id'] ?? 0))]);
        case 'wh_run':
            // Process due/failed deliveries now — gives no-cron hosts a manual
            // retry button (the same work db/webhooks_run.php or tasks/cron.php does).
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Webhooks::runQueue(25);
            AdminAudit::log('webhooks', 'queue_run', 'webhooks', 'Ran the webhook queue by hand: ' . $r['ok'] . ' of ' . $r['processed'] . ' delivered');
            json_out(['ok' => true, 'result' => $r]);

        // ---- API tokens for integrations (inbound) ----
        case 'apptoken_list':
            json_out(['ok' => true, 'tokens' => AppTokens::all(), 'scopes' => AppTokens::SCOPES]);
        case 'apptoken_create':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            json_out(['ok' => true] + AppTokens::issue((string) ($body['name'] ?? ''), is_array($body['scopes'] ?? null) ? $body['scopes'] : []));
        case 'apptoken_revoke':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            AppTokens::revoke((int) ($body['id'] ?? 0));
            json_out(['ok' => true]);

        // ---- System / configuration health ----
        case 'sys_health':
            json_out(['ok' => true, 'groups' => Config::diagnostics()]);
        /* What is waiting on somebody — only what this viewer may act on. */
        case 'today':
            json_out(['ok' => true] + StudioToday::for($role, AdminRoles::currentCaps(), strtolower(av_admin_actor())));
        /* Owners and due dates on queue items (lib/QueueOwners.php): who has it, by when. */
        case 'queue_board': {
            $qk = (string) ($_GET['queue'] ?? '');
            if (!isset(QueueOwners::QUEUES[$qk]) || !StudioToday::canSee($role, AdminRoles::currentCaps(), $qk)) json_out(['ok' => false, 'error' => 'Not a queue you can open.'], 403);
            $flt = (string) ($_GET['filter'] ?? 'all');
            if (!in_array($flt, ['all', 'mine', 'unassigned', 'late'], true)) $flt = 'all';
            json_out(['ok' => true, 'queue' => $qk, 'label' => QueueOwners::QUEUES[$qk]['label'], 'filter' => $flt, 'me' => strtolower(av_admin_actor()),
                      'items' => array_slice(QueueOwners::board($qk, av_admin_actor(), $flt), 0, 200), 'admins' => QueueOwners::assignable()]);
        }
        case 'queue_assign':
        case 'queue_release': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $qk = (string) ($body['queue'] ?? '');
            if (!isset(QueueOwners::QUEUES[$qk]) || !StudioToday::canSee($role, AdminRoles::currentCaps(), $qk)) json_out(['ok' => false, 'error' => 'Not a queue you can open.'], 403);
            /* A partnership enquiry is never owned by the person who sent it (lib/Partnerships::take). */
            if ($action === 'queue_assign' && $qk === 'partners') {
                $r = Partnerships::take((int) ($body['id'] ?? 0), (string) ($body['assignee'] ?? ''), (string) ($body['due_by'] ?? ''), av_admin_actor());
                json_out($r, $r['ok'] ? 200 : (($r['code'] ?? '') === 'own_record' ? 403 : 422));
            }
            $r = $action === 'queue_assign'
                ? QueueOwners::assign($qk, (int) ($body['id'] ?? 0), (string) (($body['assignee'] ?? '') !== '' ? $body['assignee'] : av_admin_actor()), (string) ($body['due_by'] ?? ''), av_admin_actor(), (string) ($body['note'] ?? ''))
                : QueueOwners::release($qk, (int) ($body['id'] ?? 0), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'dashboard': {
            // At-a-glance overview for the Studio landing view. Every count is
            // best-effort (try/catch → 0) so a missing table never 500s the page.
            $pdo = Database::pdo();
            $cnt = function (string $sql) use ($pdo): int { try { return (int) $pdo->query($sql)->fetchColumn(); } catch (Throwable $e) { return 0; } };
            try { $pending = count((new DiaryJournal())->pendingPublic()); } catch (Throwable $e) { $pending = 0; }
            // Email/delivery health, distilled from the same signals as the System page.
            $mailReady = Mailer::configured();
            $mailHost  = defined('SMTP_HOST') ? (string) SMTP_HOST : '';
            /* The three health numbers come from the full diagnostics, which
               decrypt every setting, count information_schema and ask each
               provider how it is set up — work the System page needs live and
               the landing view does not, on every console load. Kept 15 minutes;
               ?fresh=1 (the System page's refresh) recomputes. */
            $health = null;
            $hc = json_decode((string) (Database::metaGet('dash_health') ?? ''), true);
            if (is_array($hc) && empty($_GET['fresh']) && (int) ($hc['at'] ?? 0) > time() - 900 && is_array($hc['h'] ?? null)) $health = $hc['h'];
            if ($health === null) {
                $health = ['ok' => 0, 'warn' => 0, 'off' => 0];
                foreach (Config::diagnostics() as $g) {
                    foreach (($g['checks'] ?? []) as $c) {
                        $st = $c['state'] ?? 'info';
                        if (isset($health[$st])) $health[$st]++;
                    }
                }
                try { Database::metaSet('dash_health', json_encode(['at' => time(), 'h' => $health])); } catch (Throwable $e) { /* best effort */ }
            }
            json_out(['ok' => true, 'stats' => [
                'diary_published'   => $cnt("SELECT COUNT(*) FROM articles WHERE status='published'"),
                'diary_drafts'      => $cnt("SELECT COUNT(*) FROM articles WHERE status<>'published'"),
                // Both things the Moderation tab holds: member submissions and
                // reader comments. One number, because it is one queue to work.
                'moderation'        => $pending + $repo->moderationCount(),
                'inbox'             => $cnt("SELECT COUNT(*) FROM enrollments"),
                'subscribers'       => $cnt("SELECT COUNT(*) FROM subscribers"),
                // Active Afrovanguard members — not dues payers (learners pay dues too) and not learners.
                'members'           => (int) Database::pdo()->query("SELECT COUNT(*) FROM lms_users u WHERE u.status = 'active' AND " . MemberRoster::memberWhere())->fetchColumn(),
                'dues_paying'       => Membership::counts()['member'],
                'courses_published' => $cnt("SELECT COUNT(*) FROM courses WHERE status='published'"),
                'enrolments'        => $cnt("SELECT COUNT(*) FROM course_enrolment"),
            ], 'email' => [
                'configured' => $mailReady,
                'host'       => $mailHost,
                'label'      => $mailReady ? ('SMTP ready · ' . ($mailHost ?: 'configured')) : 'SMTP not configured',
            ], 'health' => $health]);
        }
        /**
         * The mail configuration, WITHOUT sending anything.
         *
         * `mail_test` already proves whether delivery works, and says so well
         * when it fails. What it cannot say is WHY, because by then the failure
         * is a transport error string. This reports the inputs: which constants
         * are present, which transports this host actually has, and which one a
         * send would reach for first.
         *
         * The password is reported only as set/not-set plus its LENGTH — enough
         * to catch the single most common misconfiguration on this stack (a
         * Gmail App Password pasted with the spaces Google displays, so 19
         * characters instead of 16) without putting a live credential in a JSON
         * response an admin might paste into a chat.
         */
        case 'mail_status': {
            $pass = defined('SMTP_PASSWORD') ? (string) SMTP_PASSWORD : '';
            // PHPMailer is the ONLY SMTP transport (lib/Smtp.php was retired), so
            // report whether it can actually be loaded rather than guessing from a
            // file path: "credentials are set" means nothing if the library that
            // uses them is missing. This used to also advertise a 'built-in SMTP
            // client' that no longer exists — a phantom third transport.
            $phpmailer = Mailer::phpMailerInfo();
            $transports = [
                'phpmailer' => $phpmailer['available'],
                'php_mail'  => function_exists('mail'),
            ];
            $smtpSet = defined('SMTP_HOST') && SMTP_HOST !== '' && defined('SMTP_PASSWORD') && SMTP_PASSWORD !== '';
            $transports['gas']   = Mailer::gasConfigured();
            $transports['relay'] = Mailer::relayConfigured();
            $mode = Mailer::transport();
            $would = $mode !== 'auto'
                ? ['smtp' => 'PHPMailer over authenticated SMTP only', 'gas' => 'Google Apps Script only (one-to-one mail; announcements are held)',
                   'resend' => 'the Resend HTTPS API only', 'host' => 'PHP mail() only'][$mode]
                : ($smtpSet && $transports['phpmailer']
                ? 'PHPMailer over authenticated SMTP'
                : ($transports['gas'] ? 'the site’s own Google Apps Script'
                : ($transports['relay'] ? 'the Google Apps Script relay (how NGG sends)' : (Mailer::resendConfigured()
                    ? 'the Resend HTTPS API'
                    : ($transports['php_mail'] ? 'PHP mail() — unauthenticated, and often filtered' : 'nothing')))));

            /* Whether the site's own config.php was READ. Without this the page
               reports an empty host and "not configured", which reads as "you
               never set credentials" — when the credentials may be sitting in a
               config.php that was never loaded. That is the one failure this
               screen exists to catch and the only one it could not name. */
            $cfgState = function_exists('av_config_state') ? av_config_state()
                : ['present' => false, 'loaded' => false, 'missing' => [], 'reason' => ''];
            $cfgNote = '';
            if ($cfgState['present'] && !$cfgState['loaded']) {
                $cfgNote = 'config.php is on the server but was NOT loaded this request'
                    . ($cfgState['reason'] ? ' — ' . $cfgState['reason'] : '')
                    . '. Any SMTP settings inside it are not in effect.';
            } elseif ($cfgState['loaded'] && $cfgState['missing']) {
                $cfgNote = 'config.php loaded. Unset secrets (each disables only its own feature): '
                    . implode(', ', $cfgState['missing']) . '.';
            } elseif (!$cfgState['present']) {
                $cfgNote = 'No config.php on the server — settings come from environment variables only.';
            }

            json_out([
                'ok'         => true,
                'configured' => Mailer::configured(),
                'config_php' => ['present' => $cfgState['present'], 'loaded' => $cfgState['loaded'],
                                 'missing_secrets' => $cfgState['missing'], 'note' => $cfgNote],
                'notifications_enabled' => !defined('ENABLE_EMAIL_NOTIFICATIONS') || (bool) ENABLE_EMAIL_NOTIFICATIONS,
                'from'       => defined('FROM_EMAIL') ? FROM_EMAIL : '(unset — falls back to SMTP_USERNAME)',
                'from_name'  => defined('FROM_NAME') ? FROM_NAME : 'Afrovanguard',
                'host'       => defined('SMTP_HOST') ? SMTP_HOST : '',
                'port'       => defined('SMTP_PORT') ? (int) SMTP_PORT : 587,
                'secure'     => defined('SMTP_SECURE') ? SMTP_SECURE : 'tls (default)',
                'username'   => defined('SMTP_USERNAME') ? SMTP_USERNAME : '',
                'password_set'    => $pass !== '',
                'password_length' => strlen($pass),
                'password_note'   => ($pass !== '' && strlen($pass) !== 16)
                    ? 'A Gmail App Password is exactly 16 characters; this one is ' . strlen($pass)
                      . '. If you pasted it with the spaces Google shows, remove them.'
                    : '',
                'transports'  => $transports,
                'phpmailer'   => $phpmailer,
                'would_use'   => $would,
                'mode'        => $mode,
                'apps_script' => ['configured' => Mailer::gasConfigured(), 'url' => AppsScriptMail::url(),
                                  'secret_set' => AppsScriptMail::secret() !== ''],
                'admin_email' => defined('ADMIN_EMAIL') ? ADMIN_EMAIL : '',
            ]);
        }

        case 'mail_test':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $to = trim((string) ($body['to'] ?? '')) ?: (string) (defined('ADMIN_EMAIL') ? ADMIN_EMAIL : (defined('FROM_EMAIL') ? FROM_EMAIL : ''));
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) json_out(['ok' => false, 'error' => 'Enter a valid address (or set ADMIN_EMAIL).'], 422);
            // Never let a mailer hiccup become a raw 500 — always return clean JSON.
            try {
                $html = Mailer::shell('Email delivery test', ['This is a test message from the Afrovanguard Studio.', 'If it reached your inbox, email delivery is working. 🎉'], null, 'Afrovanguard email test');
                $sent = Mailer::send($to, 'Afrovanguard — email test', $html);
                $via  = method_exists('Mailer', 'lastTransport') ? Mailer::lastTransport() : '';
            } catch (\Throwable $e) {
                error_log('[mail_test] ' . $e->getMessage());
                json_out(['ok' => false, 'to' => $to, 'configured' => Mailer::configured(), 'transport' => '', 'detail' => 'Send failed: ' . $e->getMessage()]);
            }
            $vianote = match ($via) {
                'smtp'   => 'authenticated SMTP',
                'gas'    => 'Google Apps Script (MailApp, from the account that deployed the script)',
                'relay'  => 'the NGG Apps Script relay',
                'resend' => 'the Resend HTTPS API',
                'mail'   => 'PHP mail() — works, but set up SMTP (a Gmail App Password in AV_SMTP_PASSWORD) or Google Apps Script for reliable, non-spam delivery',
                default  => $via,
            };
            // When a fallback carried it, say what failed first — "sent" alone
            // hides an SMTP that is broken for every message.
            $before = Mailer::lastFailures();
            json_out(['ok' => $sent, 'to' => $to, 'configured' => Mailer::configured(), 'transport' => $via,
                'mode' => Mailer::transport(), 'tried' => Mailer::lastTried(), 'failed_first' => $sent ? $before : [],
                'detail' => $sent
                ? ('Sent via ' . $vianote . ($before ? ' — after: ' . implode(' | ', $before) : '') . ' — check the inbox (and spam folder).')
                : ('Send failed: ' . (Mailer::lastError() ?: 'unknown error') . (Mailer::configured() ? '' : ' — nothing is configured. Set up Google Apps Script (Rules & AI → Setup → Email; docs/EMAIL-APPS-SCRIPT.md — the simplest), or SMTP_HOST, SMTP_USERNAME and AV_SMTP_PASSWORD (a 16-char Gmail App Password), via .htaccess SetEnv or config.php.'))]);

        /* The site's own Google Apps Script: set up? reachable? whose account?
           how much may it still send today? A READ — it sends nothing — but it
           is an outbound call, so POST + CSRF like mail_test. */
        case 'mail_gas_check': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            if (!av_rate_ok('mail_gas_check', 20, 300)) json_out(['ok' => false, 'error' => 'Too many checks — wait a moment.'], 429);
            $url = AppsScriptMail::url();
            $out = ['configured' => AppsScriptMail::configured(), 'url_set' => $url !== '',
                    'secret_set' => AppsScriptMail::secret() !== '', 'mode' => Mailer::transport(),
                    'reachable' => false, 'account' => '', 'remaining' => null];
            if (!$out['configured']) {
                json_out($out + ['ok' => false, 'detail' => !$out['url_set']
                    ? 'Not set up: no Apps Script web-app URL. Rules & AI → Setup → Email (step-by-step: docs/EMAIL-APPS-SCRIPT.md).'
                    : 'Not set up: no Apps Script secret. Rules & AI → Setup → Email → Apps Script secret.']);
            }
            $c = AppsScriptMail::boot()->check();
            json_out(array_merge($out, ['ok' => (bool) $c['ok'], 'reachable' => (bool) $c['reachable'],
                'account' => (string) $c['account'], 'remaining' => $c['remaining'], 'detail' => (string) $c['detail']]));
        }

        // ---- Studio AI guide: answer "how do I…" questions about running the site ----
        case 'guide_ask': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $q = trim((string) ($body['q'] ?? ''));
            if (mb_strlen($q) < 3) json_out(['ok' => false, 'error' => 'Ask a fuller question.'], 422);
            if (!AvRouter::available()) {
                json_out(['ok' => true, 'configured' => false, 'answer' => 'The AI guide isn’t enabled yet. Set an AI provider key (via .htaccess SetEnv or config.php) to turn on the assistant — any one of: ' . AvRouter::keyHint() . '. In the meantime, see the How-to sections on this page.']);
            }
            $sys = "You are the Afrovanguard Studio Assistant — a concise, friendly in-app guide for the administrator of the Afrovanguard nonprofit website (afrovanguard.org.ng). "
                . "Answer ONLY about operating this admin panel (\"the Studio\") and the public site. The Studio's sections are: "
                . "Overview (at-a-glance metrics + email/delivery health); Diary (create, edit, publish entries and import from WordPress); Moderation (approve member journal submissions); Inbox (enrolment messages + newsletter subscribers); Academy (courses, modules, lessons, rosters, certificates, payments); Members & People (member accounts, access levels, team profiles); Celebrations; Communities; Webhooks (outbound integrations + app tokens for bots/agents); Sign-in (passwordless OTP / password policy + the sign-in illustrations); System (configuration health, send a test email, database). "
                . "Give short, numbered, practical steps. Refer to the left sidebar tabs by name. If asked something off-topic, gently steer back to running the site. Never invent settings that don't exist; if unsure, say so and point to the System tab.";
            $hist = [];
            foreach ((array) ($body['history'] ?? []) as $h) {
                if (!is_array($h)) continue;
                $hist[] = ['role' => (($h['role'] ?? '') === 'bot' ? 'assistant' : 'user'), 'text' => (string) ($h['text'] ?? '')];
            }
            $ai = AvRouter::complete(AvRouter::JOB_BULK, $q, ['system' => $sys, 'history' => $hist, 'actor' => 'studio.guide']);
            json_out(['ok' => (bool) $ai['ok'], 'configured' => true,
                      'answer' => $ai['ok'] ? $ai['text'] : ('Sorry — the assistant couldn’t answer just now. ' . (string) ($ai['error'] ?? ''))]);
        }

        /* ════ Mentorship & mentor–mentee management ════ */
        case 'mentorship_stats':    json_out(['ok' => true, 'stats' => Mentorship::adminStats()]);
        case 'mentorship_mentors':  json_out(['ok' => true, 'mentors' => Mentorship::adminMentors((string) ($_GET['segment'] ?? ''), (string) ($_GET['approval'] ?? ''), (string) ($_GET['q'] ?? ''))]);
        case 'mentorship_pairings': json_out(['ok' => true, 'pairings' => Mentorship::adminPairings((string) ($_GET['segment'] ?? ''), (string) ($_GET['status'] ?? ''), isset($_GET['cohort']) && $_GET['cohort'] !== '' ? (int) $_GET['cohort'] : -1, (string) ($_GET['q'] ?? ''))]);
        case 'mentorship_inactive': json_out(['ok' => true, 'pairs' => Mentorship::inactivePairs((int) ($_GET['days'] ?? 0))]);

        /* ── Report §20 — the promotion queue. The AI writes the case; this
           endpoint never changes a level. mem_save remains the one path that
           does, so there is no second promote route to drift. ── */
        case 'promotion_queue':
            json_out(['ok' => true, 'queue' => Promotion::queue()]);

        case 'promotion_review': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            if (!av_rate_ok('promotion_review', 20, 600)) json_out(['ok' => false, 'error' => 'Too many reviews — wait a moment.'], 429);
            $r = Promotion::review((int) ($body['user_id'] ?? 0), !empty($body['force']));
            json_out(['ok' => !empty($r['ok']), 'review' => $r['review'] ?? null, 'error' => $r['reason'] ?? null]);
        }

        case 'promotion_defer': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $actor = av_admin_role() ?: 'admin';
            $r = Promotion::defer((int) ($body['user_id'] ?? 0), (string) ($body['note'] ?? ''), $actor);
            if (!empty($r['ok'])) AdminAudit::log('rules', 'promotion_deferred', (string) ($body['user_id'] ?? 0), 'Set a promotion review aside');
            json_out($r, !empty($r['ok']) ? 200 : 422);
        }

        case 'promotion_reopen': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Promotion::reopen((int) ($body['user_id'] ?? 0), av_admin_role() ?: 'admin');
            json_out($r, !empty($r['ok']) ? 200 : 422);
        }

        // Report §21/§31/§38 — the leadership brief. Read the latest, or write one
        // now. The figures are always counted, never inferred; see lib/Brief.php.
        /* ════ AI Ops — is the machinery running, and what is it costing ════ */
        case 'aiops': {
            $days = (int) ($_GET['days'] ?? 7);
            json_out(['ok' => true, 'ops' => AiOps::snapshot($days)]);
        }

        /* Run the scheduled tasks by hand. The board's most useful button: when
           the heartbeat says cron is dead, the next question is always whether
           the tasks themselves still work, and this answers it without shell
           access. Deliberately NOT a force — it runs the same self-limiting
           sweeps cron runs, so pressing it twice does nothing the second time. */
        case 'aiops_cron': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $out = [];
            $t0 = microtime(true);
            if (class_exists('Accountability')) $out['accountability'] = AiOps::run('accountability', static fn() => Accountability::sweep());
            if (class_exists('Agenda'))         $out['agendas']        = AiOps::run('agendas', static fn() => Agenda::sweep());
            if (class_exists('MeetingClock'))   $out['meeting_clock']  = AiOps::run('meeting_clock', static fn() => MeetingClock::sweep());
            if (class_exists('MeetingMinutes')) $out['meetings_live']  = AiOps::run('meetings_live', static fn() => MeetingMinutes::sweep());
            if (class_exists('Promotion'))      $out['promotions']     = AiOps::run('promotions', static fn() => Promotion::sweep());
            if (class_exists('Brief')) {
                AiOps::run('brief', static function () use (&$out) {
                    $wrote = [];
                    foreach (['week', 'month'] as $bp) {
                        $g = Brief::generate($bp);
                        if (empty($g['skipped'])) $wrote[] = $bp === 'week' ? 'the weekly brief' : 'the monthly brief';
                    }
                    $out['brief'] = $wrote ? implode(' and ', $wrote) : 'nothing due';
                    return $wrote ? ['wrote' => implode(' and ', $wrote), 'skipped' => false]
                                  : ['skipped' => true, 'why' => 'no brief was due'];
                });
            }
            if (class_exists('AdminAudit')) { try { AdminAudit::log('rules', 'aiops_cron_run', '', 'Ran the scheduled AI tasks by hand from the Ops board'); } catch (Throwable $e) {} }
            json_out(['ok' => true, 'ran' => $out, 'ms' => (int) round((microtime(true) - $t0) * 1000)]);
        }

        case 'brief_latest': {
            $period = (string) ($_GET['period'] ?? 'week');
            if (!in_array($period, Brief::periods(), true)) $period = 'week';
            json_out(['ok' => true, 'period' => $period, 'brief' => Brief::latest($period)]);
        }

        case 'brief_run': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            // Each run is a model call and a full sweep of every pairing, so it is
            // rate limited like the other AI actions rather than left to a button.
            if (!av_rate_ok('brief_run', 6, 600)) json_out(['ok' => false, 'error' => 'Too many briefs — wait a moment.'], 429);
            $period = (string) ($body['period'] ?? 'week');
            if (!in_array($period, Brief::periods(), true)) json_out(['ok' => false, 'error' => 'Unknown period.'], 422);
            $r = Brief::generate($period, true);
            AdminAudit::log('rules', 'brief_generated', $period, 'Generated the ' . $period . ' leadership brief');
            json_out(['ok' => !empty($r['ok']), 'period' => $period, 'brief' => Brief::latest($period)]);
        }

        // Report §15 — every active pairing graded Green/Amber/Red, worst first,
        // each carrying the behaviour that produced the grade. §3A is explicit
        // that character must not collapse to a number, so the reasons travel
        // with the status and the UI shows them rather than a bare dot.
        case 'coi_dashboard':
            json_out(CoiDashboard::overview((string) ($_GET['segment'] ?? 'org'), (int) ($_GET['days'] ?? 30)));
        case 'coi_dashboard_export': {
            $o = CoiDashboard::overview((string) ($_GET['segment'] ?? 'org'), (int) ($_GET['days'] ?? 30));
            $rows = CoiDashboard::csvRows($o);
            /* Circle and Lead names with their numbers: logged first, with a count, like the pairings export. */
            AdminAudit::log('mentorship', 'coi_dashboard_export', $o['segment'], 'Exported the COI dashboard: ' . (count($rows) - 1) . ' circle(s), last ' . $o['days'] . ' days');
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="coi-circles-' . $o['segment'] . '-' . $o['to'] . '.csv"');
            $out = fopen('php://output', 'w');
            foreach ($rows as $r) fputcsv($out, array_map(static fn($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v, $r));
            fclose($out);
            exit;
        }
        case 'mentorship_health': {
            $rows = [];
            foreach (Accountability::activePairs() as $p) {
                $h = Accountability::health($p['id']);
                $rows[] = [
                    'id'      => $p['id'],
                    'mentor'  => $p['mentor'],
                    'mentee'  => $p['mentee'],
                    'segment' => $p['segment'],
                    'status'  => $h['status'],
                    'rate'    => $h['rate'],
                    'streak'  => $h['miss_streak'],
                    'quiet'   => $h['quiet_days'],
                    'reasons' => $h['reasons'],
                    'escalations' => count(Accountability::historyFor($p['id'])),
                ];
            }
            $rank = ['red' => 0, 'amber' => 1, 'green' => 2];
            usort($rows, fn($a, $b) => [$rank[$a['status']], -$a['streak']] <=> [$rank[$b['status']], -$b['streak']]);
            $counts = ['red' => 0, 'amber' => 0, 'green' => 0];
            foreach ($rows as $r) $counts[$r['status']]++;
            json_out(['ok' => true, 'pairs' => $rows, 'counts' => $counts, 'since' => Accountability::watermark()]);
        }
        /* ── Circles of Influence: the Studio board (lib/Circles.php, COI Phase 3) ── */
        case 'circles_board': {
            $seg = (string) ($_GET['segment'] ?? 'org') === 'external' ? 'external' : 'org';
            json_out(['ok' => true, 'circles' => Circles::board($seg), 'unplaced' => Circles::unplaced($seg), 'moves' => Circles::moveRequests(), 'size' => Circles::size(),
                // Shareable journal stories, with the author's consent (ADR 0016). Never private or Lead-only entries.
                'stories' => InfluenceJournal::stories(30),
                // Influence Reports (ADR 0017): counts, and corrections the Lead has not resolved.
                'reports' => InfluenceReports::staffSummary(), 'lead_feedback' => LeadFeedback::staffBoard()]);
        }
        case 'circles_form_plan':
        case 'circles_form': {
            // Form circles for everyone waiting (ADR 0130): preview, then apply. Staff are never placed or made Lead by their own hand.
            $seg = (string) ($action === 'circles_form' ? ($body['segment'] ?? 'org') : ($_GET['segment'] ?? 'org')) === 'external' ? 'external' : 'org';
            $me = class_exists('LmsAuth') ? (LmsAuth::user() ?: []) : [];
            $actor = (int) ($me['id'] ?? 0);
            if ($action === 'circles_form_plan') json_out(['ok' => true] + Circles::formPlan($seg, $actor));
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $res = Circles::formApply($seg, av_admin_actor(), $actor);
            AdminAudit::log('mentorship', 'circles_form', $seg, 'Formed circles: ' . $res['opened'] . ' opened, ' . $res['placed'] . ' members placed, ' . count($res['refused']) . ' refused, ' . count($res['waiting']) . ' still waiting');
            json_out($res);
        }
        case 'coi_register_plan':
        case 'coi_register_load': {
            // The founding circles COI 001–009 (ADR 0142): preview the name matches, then load. Never by someone in the register.
            $pick = array_map('intval', (array) (($action === 'coi_register_load' ? $body : $_GET)['pick'] ?? []));
            if ($action === 'coi_register_plan') {
                if (isset($_GET['pick']) && is_string($_GET['pick'])) $pick = array_map('intval', (array) (json_decode($_GET['pick'], true) ?: []));
                json_out(['ok' => true] + CoiRegister::plan($pick));
            }
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $me = class_exists('LmsAuth') ? (LmsAuth::user() ?: []) : [];
            $res = CoiRegister::load($pick, av_admin_actor(), (int) ($me['id'] ?? 0));
            if (!empty($res['ok'])) AdminAudit::log('mentorship', 'coi_register_load', 'COI 001-009', 'Loaded the COI register: ' . $res['opened'] . ' opened, ' . $res['reused'] . ' reused, ' . $res['placed'] . ' placed, ' . $res['moved'] . ' moved, ' . $res['released'] . ' made room, ' . count($res['skipped']) . ' skipped, ' . count($res['refused']) . ' refused');
            json_out($res, empty($res['ok']) ? 400 : 200);
        }
        case 'circles_hand_over': {
            // A circle passes to one of its members (ADR 0141): to reverse an automatic hand-over, or by staff decision. Never to or from yourself.
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $me = class_exists('LmsAuth') ? (LmsAuth::user() ?: []) : [];
            $cid = (int) ($body['circle_id'] ?? 0); $to = (int) ($body['user_id'] ?? 0); $why = (string) ($body['reason'] ?? '');
            $res = Circles::handOver($cid, $to, $why, av_admin_actor(), (int) ($me['id'] ?? 0));
            if (!empty($res['ok'])) AdminAudit::log('mentorship', 'circles_hand_over', (string) $cid, 'Circle #' . $cid . ' passed from member #' . $res['from'] . ' to member #' . $to . ': ' . mb_substr($why, 0, 200));
            json_out($res, empty($res['ok']) ? 400 : 200);
        }
        case 'circles_place':
        case 'circles_move':
        case 'circles_move_close': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $by = av_admin_actor();
            $me = class_exists('LmsAuth') ? (LmsAuth::user() ?: []) : [];
            $actor = (int) ($me['id'] ?? 0);   // own-record refusal: staff never act on their own place
            $uid = (int) ($body['user_id'] ?? 0); $cid = (int) ($body['circle_id'] ?? 0);
            $res = match ($action) {
                'circles_place'      => Circles::staffPlace($uid, $cid, $by, $actor),
                'circles_move'       => Circles::staffMove($uid, $cid, (string) ($body['reason'] ?? ''), $by, $actor),
                'circles_move_close' => Circles::closeMoveRequest((int) ($body['id'] ?? 0), (string) ($body['note'] ?? ''), $by, $actor),
            };
            if (!empty($res['ok'])) AdminAudit::log('mentorship', $action, (string) ($action === 'circles_move_close' ? (int) ($body['id'] ?? 0) : $uid),
                match ($action) { 'circles_place' => 'Placed member #' . $uid . ' in circle #' . $cid, 'circles_move' => 'Moved member #' . $uid . ' to circle #' . $cid . ': ' . mb_substr((string) ($body['reason'] ?? ''), 0, 200), default => 'Closed a circle move request' });
            json_out($res, !empty($res['ok']) ? 200 : 422);
        }
        case 'reports_resolve': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $by = av_admin_actor();
            $tid = (int) ($body['thread_id'] ?? 0);
            $me = class_exists('LmsAuth') ? (LmsAuth::user() ?: []) : [];
            $res = InfluenceReports::resolve(0, $tid, (string) ($body['note'] ?? ''), $by !== '' ? $by : 'staff', (int) ($me['id'] ?? 0));
            if (!empty($res['ok'])) AdminAudit::log('mentorship', 'reports_resolve', (string) $tid, 'Resolved a correction to an Influence Report');
            json_out($res, !empty($res['ok']) ? 200 : 422);
        }
        case 'leadfb_moderate': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $by = av_admin_actor();
            $me = class_exists('LmsAuth') ? (LmsAuth::user() ?: []) : [];
            $fid = (int) ($body['id'] ?? 0);
            $dec = (string) ($body['decision'] ?? '');
            $res = LeadFeedback::moderate($fid, $dec, (string) ($body['reason'] ?? ''), $by !== '' ? $by : 'staff', (int) ($me['id'] ?? 0));
            if (!empty($res['ok'])) AdminAudit::log('mentorship', 'leadfb_moderate', (string) $fid, $dec === 'approve' ? 'Approved a comment on a Circle Lead' : 'Hid a comment on a Circle Lead');
            json_out($res, !empty($res['ok']) ? 200 : 422);
        }
        case 'mentorship_cohorts':  json_out(['ok' => true, 'cohorts' => Mentorship::listCohorts((string) ($_GET['segment'] ?? ''))]);
        case 'mentorship_find_users': json_out(['ok' => true, 'users' => Mentorship::findUsers((string) ($_GET['q'] ?? ''), (string) ($_GET['segment'] ?? ''))]);
        case 'mentorship_approve': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $uid = (int) ($body['user_id'] ?? 0); $prev = Mentorship::approvalOf($uid);
            if ($prev === '') json_out(['ok' => false, 'error' => 'No mentor profile.'], 404);
            Mentorship::setMentorApproval($uid, 'approved');
            AdminAudit::log('mentorship', 'mentor_approved', (string) $uid, 'Approved mentor', ['class' => 'Mentorship', 'op' => 'mentor_approval', 'args' => ['uid' => $uid, 'to' => $prev], 'label' => 'Undo approval']);
            json_out(['ok' => true]);
        }
        case 'mentorship_decline': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $uid = (int) ($body['user_id'] ?? 0); $prev = Mentorship::approvalOf($uid);
            if ($prev === '') json_out(['ok' => false, 'error' => 'No mentor profile.'], 404);
            Mentorship::setMentorApproval($uid, 'declined');
            AdminAudit::log('mentorship', 'mentor_declined', (string) $uid, 'Declined mentor', ['class' => 'Mentorship', 'op' => 'mentor_approval', 'args' => ['uid' => $uid, 'to' => $prev], 'label' => 'Undo decline']);
            json_out(['ok' => true]);
        }
        case 'mentorship_add': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $res = Mentorship::adminAddMentor((string) ($body['email'] ?? ''), $body);
            if (!empty($res['ok'])) AdminAudit::log('mentorship', 'mentor_added', (string) ($body['email'] ?? ''), 'Added mentor directly (' . ($res['segment'] ?? '') . ')');
            json_out($res, !empty($res['ok']) ? 200 : 422);
        }
        case 'mentorship_assign': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $res = Mentorship::adminAssign((int) ($body['mentor_id'] ?? 0), (int) ($body['mentee_id'] ?? 0), (int) ($body['cohort_id'] ?? 0), (string) ($body['programme'] ?? ''));
            if (!empty($res['ok'])) AdminAudit::log('mentorship', 'pair_assigned', (string) $res['id'], 'Assigned mentee to mentor', ['class' => 'Mentorship', 'op' => 'pair_delete', 'args' => ['id' => (int) $res['id']], 'label' => 'Undo assignment']);
            json_out($res, !empty($res['ok']) ? 200 : 422);
        }
        case 'mentorship_reassign': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $id = (int) ($body['id'] ?? 0);
            $res = Mentorship::adminReassign($id, (int) ($body['mentor_id'] ?? 0));
            if (!empty($res['ok'])) AdminAudit::log('mentorship', 'pair_reassigned', (string) $id, 'Reassigned pairing to a new mentor', ['class' => 'Mentorship', 'op' => 'pair_mentor', 'args' => ['id' => $id, 'to' => (int) $res['prev_mentor']], 'label' => 'Undo reassign']);
            json_out($res, !empty($res['ok']) ? 200 : 422);
        }
        case 'mentorship_set_status': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $id = (int) ($body['id'] ?? 0); $to = (string) ($body['status'] ?? '');
            $row = Mentorship::pairRow($id);
            if (!$row) json_out(['ok' => false, 'error' => 'Pairing not found.'], 404);
            if (!Mentorship::setPairStatus($id, $to)) json_out(['ok' => false, 'error' => 'Bad status.'], 422);
            AdminAudit::log('mentorship', 'pair_' . $to, (string) $id, 'Set pairing to ' . $to, ['class' => 'Mentorship', 'op' => 'pair_status', 'args' => ['id' => $id, 'to' => (string) $row['status']], 'label' => 'Undo (back to ' . $row['status'] . ')']);
            json_out(['ok' => true]);
        }
        case 'mentorship_cohort_create': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $res = Mentorship::createCohort($body);
            if (!empty($res['ok'])) AdminAudit::log('mentorship', 'cohort_created', (string) ($res['id'] ?? ''), 'Created cohort ' . (string) ($body['name'] ?? ''));
            json_out($res, !empty($res['ok']) ? 200 : 422);
        }
        case 'mentorship_cohort_status': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            json_out(Mentorship::setCohortStatus((int) ($body['id'] ?? 0), (string) ($body['status'] ?? '')));
        }
        case 'mentorship_export': {
            $rows = Mentorship::exportPairings((string) ($_GET['segment'] ?? ''));
            /* Names and emails of mentors and mentees. Same reasoning as
               the summit export above: logged first, with a count. */
            AdminAudit::log('mentorship', 'mentorship_export', (string) ($_GET['segment'] ?? 'all'),
                'Exported ' . max(0, count($rows) - 1) . ' mentorship pairing(s) — names and emails');
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="mentorship-pairings.csv"');
            $out = fopen('php://output', 'w');
            foreach ($rows as $r) Csv::put($out, (array) $r);
            fclose($out); exit;
        }

        /* ════ D'Vanguard National Summit — seat claims ════
           The public page at /academy/dns/ is an unauthenticated intake with no
           other surface: without these four actions a seat claim lands in the
           database and nobody ever sees it. `mail` on each row is the delivery
           the registrant actually got, so a misconfigured mailer shows up as a
           resendable queue instead of silence. */
        case 'summit_list': {
            $rows = Summit::search(
                (string) ($_GET['q'] ?? ''),
                (string) ($_GET['mail'] ?? '')
            );
            json_out([
                'ok'      => true,
                'rows'    => $rows,
                'stats'   => Summit::stats(),
                'edition' => Summit::EDITION,
                'summit'  => ['name' => Summit::facts()['name'], 'label' => Summit::facts()['edition']],
                // The list leads with delivery, so it needs to say whether mail
                // could work at all — an empty "sent" column means one thing when
                // SMTP is configured and quite another when it is not.
                'mail'    => ['configured' => Mailer::configured()],
            ]);
        }
        case 'summit_resend': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $id  = (int) ($body['id'] ?? 0);
            $row = Summit::find($id);
            if (!$row) json_out(['ok' => false, 'error' => 'No such registration.'], 404);
            $res = Summit::notify($id, $row);
            json_out([
                'ok'     => (bool) $res['ok'],
                'id'     => $id,
                'detail' => $res['ok']
                    ? ('Confirmation sent to ' . $row['email'] . '.')
                    : ('Send failed: ' . ($res['error'] ?: 'unknown error')
                       . (Mailer::configured() ? '' : ' — nothing is configured. Set MAIL_RELAY_URL + MAIL_RELAY_SECRET (NGG\'s Apps Script), or SMTP_HOST, SMTP_USERNAME and AV_SMTP_PASSWORD, then try again.')),
            ]);
        }
        case 'summit_resend_failed': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            // Bounded per call: a backlog is cleared in batches rather than in one
            // request that a shared host will time out halfway through.
            $sent = 0; $failed = 0; $last = '';
            foreach (Summit::search('', 'failed', 25) as $row) {
                $res = Summit::notify((int) $row['id'], $row);
                if ($res['ok']) $sent++; else { $failed++; $last = (string) $res['error']; }
            }
            json_out(['ok' => true, 'sent' => $sent, 'failed' => $failed, 'detail' => $failed
                ? ($sent . ' sent, ' . $failed . ' still failing — ' . ($last ?: 'unknown error'))
                : ($sent ? ($sent . ' confirmation(s) sent.') : 'Nothing was waiting to be sent.')]);
        }
        case 'summit_export': {
            $rows = Summit::search((string) ($_GET['q'] ?? ''), (string) ($_GET['mail'] ?? ''), 2000);
            /* Logged BEFORE the bytes go out, and with a count. This is
               every registrant's name, email, phone, location and the
               message they typed; it left the building with no record
               that it had. Logged first because once the CSV is streamed
               the request exits and nothing after it runs. */
            AdminAudit::log('summit', 'summit_export', Summit::EDITION,
                'Exported ' . count($rows) . ' summit registration(s) — names, emails, phones, messages');
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="summit-' . Summit::EDITION . '-registrations.csv"');
            $out = fopen('php://output', 'w');
            Csv::put($out, ['ID', 'Name', 'Email', 'Phone', 'Location', 'Organisation',
                            'Pillar', 'Seats', 'Heard via', 'Message', 'Emailed', 'Mail error', 'Registered']);
            foreach ($rows as $r) {
                Csv::put($out, [$r['id'], $r['name'], $r['email'], $r['phone'], $r['location'],
                                $r['organisation'], $r['pillar'], $r['seats'], $r['heard'],
                                $r['message'], ($r['notified_at'] ?? '') !== '' ? 'yes' : 'no',
                                $r['notify_error'] ?? '', $r['created_at']]);
            }
            fclose($out); exit;
        }

        /* ════ Setting the AI up, from the Studio ════
           Credentials used to live only in .env or config.php — a file above the
           web root on shared hosting, which most administrators will never edit.
           Keys are encrypted at rest and NEVER returned to the browser: the
           Studio sees a masked preview and nothing more. */
        case 'setup_get':
            json_out(array_merge(['ok' => true], AvSettings::describe(), ['testable' => AvSettings::testable()]));

        case 'setup_save': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $vals = (array) ($body['values'] ?? []);
            /* Who changed it, by name: "admin" told nobody which admin (ADR 0112). */
            $res = AvSettings::save($vals, av_admin_actor());
            // Audit the KEYS that changed, never the values — an audit trail that
            // records a credential is a credential store nobody remembers exists.
            if (($res['saved'] ?? 0) > 0) {
                AdminAudit::log('rules', 'setup_saved', implode(',', array_keys($vals)),
                    'Updated ' . (int) $res['saved'] . ' setup value' . ((int) $res['saved'] === 1 ? '' : 's'), null, null,
                    AdminAudit::changes(array_fill_keys(array_keys($vals), ''), $vals, array_keys($vals)));   // every setup value is treated as secret: "(changed)", never the value
            }
            json_out(array_merge($res, AvSettings::describe(), ['testable' => AvSettings::testable()]));
        }

        case 'setup_test': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            if (!av_rate_ok('setup_test', 30, 300)) json_out(['ok' => false, 'error' => 'Too many tests — wait a moment.'], 429);
            $what = (string) ($body['what'] ?? '');
            $res = AvSettings::test($what);
            AvSettings::recordTest($what, $res, av_admin_actor());
            json_out(array_merge(['ok' => true], $res, ['health' => AvSettings::health()]));
        }

        /* ════ Collecting this site's CFIS key from CFIS ════
           The key used to be printed on a terminal at CACENTRE and carried
           here by a person. Finance now issues a pairing code — fifteen
           minutes, one use — and this redeems it, so the key travels machine
           to machine and is never displayed on either side. See
           lib/CfisPairing.php for why a second credential is needed at all. */
        case 'setup_cfis_pair': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            /* Tighter than setup_test: this one redeems a credential. A code
               is 80 bits and expires, so guessing is not the worry — the rate
               at which this site will ask should just look like a person
               typing a code, because that is all it ever is. */
            if (!av_rate_ok('setup_cfis_pair', 10, 600)) json_out(['ok' => false, 'error' => 'Too many pairing attempts — wait a few minutes.'], 429);
            $res = CfisPairing::pair((string) ($body['code'] ?? ''), av_admin_role() ?: 'admin');
            if (!empty($res['ok'])) {
                /* The fingerprint, never the key — it is the value an
                   operator compares with what finance has on screen, and it
                   is useless to anybody who reads the audit log. */
                AdminAudit::log('rules', 'cfis_paired', (string) ($res['source'] ?? ''),
                    'Collected the CFIS signing key (key ' . (string) ($res['fingerprint'] ?? '') . ')');
            }
            json_out(array_merge($res, ['testable' => AvSettings::testable()]));
        }

        /* ════ The AI bench, the chat console, and the approval queue ════
           Testing a prompt used to mean waiting for a real meeting to end and
           reading what came out. These let an administrator exercise every
           capability on demand, talk to the assistant, and approve or reject
           anything it proposes for itself. */
        case 'ai_status':
            json_out([
                'ok'            => true,
                'capabilities'  => AvLab::capabilities(),
                'tools'         => AvTools::describe(),
                'agent'         => ['available' => AvAgent::available(), 'provider' => AvAgent::provider(), 'tiers' => AvAgent::tiersFor('admin')],
                'search'        => ['provider' => AvWeb::searchProvider(), 'why' => AvWeb::whyUnavailable('web_search')],
                'pending'       => AvTools::pendingCount(),
            ]);

        case 'ai_run': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            // Each run costs a model call, so this is rate-limited per admin
            // session rather than left open to a held-down button.
            if (!av_rate_ok('ai_run', 60, 300)) json_out(['ok' => false, 'error' => 'Too many runs — wait a moment.'], 429);
            $r = AvLab::run((string) ($body['capability'] ?? ''), [
                'text' => (string) ($body['text'] ?? ''),
                'tool' => (string) ($body['tool'] ?? ''),
                'args' => (array)  ($body['args'] ?? []),
            ], av_admin_role() ?: 'admin');
            json_out(array_merge(['ok' => !empty($r['ok'])], $r));
        }

        case 'ai_chat': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            if (!av_rate_ok('ai_chat', 90, 300)) json_out(['ok' => false, 'error' => 'Too many messages — wait a moment.'], 429);
            $history = [];
            foreach ((array) ($body['history'] ?? []) as $h) {
                if (!is_array($h)) continue;
                $history[] = ['role' => (string) ($h['role'] ?? 'user'), 'text' => (string) ($h['text'] ?? '')];
            }
            $r = AvAgent::run((string) ($body['message'] ?? ''), [
                'history' => $history,
                'tiers'   => AvAgent::tiersFor('admin'),
                'actor'   => av_admin_role() ?: 'admin',
            ]);
            json_out(array_merge(['ok' => !empty($r['ok'])], $r, ['pending' => AvTools::pendingCount()]));
        }

        case 'ai_proposals':
            json_out(['ok' => true, 'proposals' => AvTools::proposals((string) ($_GET['status'] ?? 'pending'))]);

        case 'ai_proposal_decide': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $id  = (int) ($body['id'] ?? 0);
            $act = (string) ($body['decision'] ?? '');
            $actor = av_admin_role() ?: 'admin';
            if ($act === 'approve') {
                $r = AvTools::approve($id, $actor);
                if (empty($r['ok'])) json_out($r, 422);
                AdminAudit::log('rules', 'ai_proposal_approved', (string) $id,
                    'Approved the AI\'s ' . (string) ($r['kind'] ?? '') . ' proposal for ' . (string) ($r['target'] ?? ''));
            } elseif ($act === 'reject') {
                if (!AvTools::reject($id, $actor, (string) ($body['note'] ?? ''))) {
                    json_out(['ok' => false, 'error' => 'Could not reject that proposal.'], 422);
                }
                AdminAudit::log('rules', 'ai_proposal_rejected', (string) $id, 'Rejected an AI proposal');
            } else {
                json_out(['ok' => false, 'error' => 'Decision must be approve or reject.'], 422);
            }
            json_out(['ok' => true, 'proposals' => AvTools::proposals('pending'), 'pending' => AvTools::pendingCount()]);
        }

        /* ════ Activity trail (per-area) + undo ════ */
        /* ── Reconcile & reports (audit L5) — Money trust, gated above ── */
        case 'fin_overview': {
            $st = (string) ($_GET['status'] ?? 'open');
            json_out(['ok' => true, 'items' => Reconcile::list(in_array($st, ['open', 'resolved', 'all'], true) ? $st : 'open'), 'open' => Reconcile::openTotals(),
                      'outcomes' => Reconcile::OUTCOMES, 'swept' => (string) (Database::metaGet('reconcile_swept_at') ?? ''),
                      'sweep_ready' => defined('PAYSTACK_SECRET_KEY') && (bool) PAYSTACK_SECRET_KEY,
                      'packs' => ReportPacks::list(), 'kinds' => ReportPacks::KINDS,
                      'last' => ['finance' => ReportPacks::lastPeriod('finance'), 'board' => ReportPacks::lastPeriod('board')],
                      'ngv_exports' => ['ledger' => AdminRoles::hasCap('ngv_money'), 'arrears' => AdminRoles::hasCap('ngv_money'), 'attendance' => AdminRoles::hasCap('ngv_attendance')]]);
        }
        case 'fin_resolve': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Reconcile::resolve((int) ($body['id'] ?? 0), (string) ($body['outcome'] ?? ''), (string) ($body['note'] ?? ''), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'fin_sweep': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            if (!av_rate_ok('fin_sweep', 6, 3600)) json_out(['ok' => false, 'error' => 'The sweep has run several times this hour. Try again later.'], 429);
            $r = Reconcile::sweep();
            AdminAudit::log('payments', 'sweep_run', '', $r['ok'] ? 'Paystack sweep: ' . $r['checked'] . ' checked, ' . $r['new'] . ' not known here' : 'Paystack sweep failed: ' . ($r['error'] ?? ''));
            json_out($r, $r['ok'] ? 200 : 502);
        }
        case 'fin_pack_make': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = ReportPacks::make((string) ($body['kind'] ?? ''), (string) ($body['period'] ?? ''), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'fin_pack': {
            $pk = ReportPacks::get((string) ($_GET['kind'] ?? ''), (string) ($_GET['period'] ?? ''));
            if (!$pk) json_out(['ok' => false, 'error' => 'No such pack yet. Make it first.'], 404);
            $fmt = (string) ($_GET['format'] ?? 'json');
            if ($fmt === 'csv' || $fmt === 'html') {
                header('Cache-Control: no-store');
                header('X-Content-Type-Options: nosniff');
                if ($fmt === 'csv') {
                    header('Content-Type: text/csv; charset=utf-8');
                    header('Content-Disposition: attachment; filename="' . $pk['kind'] . '-pack-' . $pk['period'] . '.csv"');
                    echo "\xEF\xBB\xBF" . ReportPacks::csv($pk);
                } else {
                    header('Content-Type: text/html; charset=utf-8');
                    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'");
                    echo ReportPacks::html($pk);
                }
                exit;
            }
            json_out(['ok' => true, 'pack' => $pk]);
        }
        /* NGV ledger, arrears and attendance as CSV (lib/NgvExports.php). Money files need NGV money,
           attendance needs NGV attendance; a Super Admin and the auditor may take any. */
        case 'ngv_export': {
            $what = (string) ($_GET['what'] ?? '');
            if (!isset(NgvExports::KINDS[$what])) json_out(['ok' => false, 'error' => 'No such export.'], 400);
            if ($role !== 'superadmin' && $role !== 'auditor' && !AdminRoles::hasCap(NgvExports::KINDS[$what])) json_out(['ok' => false, 'error' => 'This export needs the ' . (AdminRoles::CAPS[NgvExports::KINDS[$what]] ?? 'right') . ' trust.'], 403);
            $to = NgvExports::day((string) ($_GET['to'] ?? ''), gmdate('Y-m-d'));
            $from = NgvExports::day((string) ($_GET['from'] ?? ''), gmdate('Y-m-01', (int) strtotime($to . ' UTC')));
            if ($from > $to) [$from, $to] = [$to, $from];
            $csv = $what === 'ledger' ? NgvExports::ledger($from, $to) : ($what === 'arrears' ? NgvExports::arrears() : NgvExports::attendance($from, $to, $what === 'attendance_summary'));
            AdminAudit::log('ngv', 'ngv_exported', $what, 'Exported NGV ' . str_replace('_', ' ', $what) . ($what === 'arrears' ? ' (today)' : ' ' . $from . ' to ' . $to) . ', ' . max(0, substr_count($csv, "\r\n") - 1) . ' rows');
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="ngv-' . $what . '-' . ($what === 'arrears' ? gmdate('Ymd') : $from . '_' . $to) . '.csv"');
            header('Cache-Control: no-store');
            echo "\xEF\xBB\xBF" . $csv;
            exit;
        }
        /* Audit L4: search the whole trail, export it, check its chain. */
        case 'audit_search': {
            $f = array_intersect_key($_GET, array_flip(['actor', 'target', 'action', 'area', 'q', 'from', 'to']));
            json_out(['ok' => true] + AdminAudit::search(array_map('strval', $f), (int) ($_GET['limit'] ?? 100), (int) ($_GET['offset'] ?? 0)) + ['areas' => AdminAudit::areas()]);
        }
        case 'audit_verify':
            json_out(['ok' => true] + AdminAudit::verify());
        case 'audit_export': {
            /* The whole trail names everybody and what they did: a Super Admin’s or an auditor’s to take away (no IP addresses in it). */
            if ($role !== 'superadmin' && $role !== 'auditor') json_out(['ok' => false, 'error' => 'A Super Admin or an auditor exports the trail.'], 403);
            $f = array_map('strval', array_intersect_key($_GET, array_flip(['actor', 'target', 'action', 'area', 'q', 'from', 'to'])));
            $csv = AdminAudit::csv($f);
            AdminAudit::log('audit', 'audit_exported', '', 'Exported the activity trail' . ($f ? ' (' . http_build_query($f) . ')' : '') . ', ' . max(0, substr_count($csv, "\r\n") - 1) . ' rows');
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="activity-' . gmdate('Ymd-His') . '.csv"');
            header('Cache-Control: no-store');
            echo "\xEF\xBB\xBF" . $csv;
            exit;
        }
        case 'activity':       json_out(['ok' => true, 'entries' => AdminAudit::recent((string) ($_GET['area'] ?? ''), (int) ($_GET['limit'] ?? 80)), 'areas' => AdminAudit::areas()]);
        case 'activity_undo': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $uid = (int) ($body['id'] ?? 0);
            /* Undoing a rules change IS a rules change: an admin may undo only the
               attendance times and days they could have set themselves. (Undo
               used to replay any rule, so an admin could reverse a Super Admin's
               fine or promotion rule.) */
            if ($role !== 'superadmin') {
                try {
                    $ust = Database::pdo()->prepare('SELECT undo FROM lms_audit WHERE id = ?'); $ust->execute([$uid]);
                    $u = json_decode((string) $ust->fetchColumn(), true);
                    if (is_array($u) && ($u['class'] ?? '') === 'AvRules') {
                        $uk = array_keys((array) (($u['args'] ?? [])['values'] ?? []));
                        if (!$uk || array_diff($uk, GateAttendance::settableBy($role))) json_out(['ok' => false, 'error' => 'Undoing that rule change needs a Super Admin.'], 403);
                    }
                } catch (Throwable $e) { json_out(['ok' => false, 'error' => 'Could not check that change.'], 500); }
            }
            json_out(AdminAudit::undo($uid));
        }

        /* ════ Admin team & roles (Super Admin only — gated above) ════ */
        case 'admins_list':
            json_out(['ok' => true,
                'admins' => array_map(static fn($a) => $a + ['mfa' => AdminMfa::isEnrolled((string) $a['email'])], AdminRoles::list()),
                'caps' => AdminRoles::CAPS,
                'me' => $role, 'me_email' => AdminRoles::email(), 'roles' => array_keys(AdminRoles::RANK),
                'default_superadmin'   => class_exists('SuperAdmin') ? SuperAdmin::defaultEmail() : '',
                'has_initial_password' => class_exists('SuperAdmin') && SuperAdmin::pendingPassword() !== '']);
        case 'superadmin_reveal': {
            // One-time reveal of the auto-generated default super-admin password,
            // then it's forgotten. (Nothing to show if an explicit
            // AV_SUPERADMIN_PASSWORD is in use.) Superadmin-gated above.
            $pw = class_exists('SuperAdmin') ? SuperAdmin::pendingPassword() : '';
            if ($pw !== '') { SuperAdmin::forgetPassword(); AdminAudit::log('admins', 'superadmin_reveal', SuperAdmin::defaultEmail(), 'Revealed the one-time default super-admin password'); }
            json_out(['ok' => true, 'email' => class_exists('SuperAdmin') ? SuperAdmin::defaultEmail() : '', 'password' => $pw]);
        }
        case 'admin_add': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $wasRole = AdminRoles::roleForEmail((string) ($body['email'] ?? ''));
            $res = AdminRoles::grant((string) ($body['email'] ?? ''), (string) ($body['role'] ?? 'editor'), av_admin_actor());
            if (!empty($res['ok']) && empty($res['unchanged'])) AdminAudit::log('admins', 'admin_added', (string) ($body['email'] ?? ''), 'Granted ' . ($body['role'] ?? '') . ' access' . (!empty($res['note']) ? ' (no second Super Admin existed to approve)' : ''),
                null, null, AdminAudit::changes(['role' => $wasRole], ['role' => (string) ($body['role'] ?? 'editor')]));
            json_out($res, !empty($res['ok']) ? 200 : (!empty($res['held']) ? 202 : 422));
        }
        /* Trusts granted per person (AdminRoles::CAPS) — Super Admin only, gated above. */
        case 'admin_caps_save': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $em = (string) ($body['email'] ?? '');
            $wasCaps = AdminRoles::capsForEmail($em);
            $res = AdminRoles::setCaps($em, (array) ($body['caps'] ?? []));
            if (!empty($res['ok'])) AdminAudit::log('admins', 'admin_caps', $em, 'Trusts: ' . ($res['caps'] ? implode(', ', $res['caps']) : 'none'),
                null, null, AdminAudit::changes(['trusts' => implode(', ', $wasCaps)], ['trusts' => implode(', ', $res['caps'])]));
            json_out($res, !empty($res['ok']) ? 200 : 422);
        }
        /* The centres an admin's NGV money acts are confined to (NgvAccess::outOfScope) — Super Admin only. */
        case 'admin_centres_save': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $em = (string) ($body['email'] ?? '');
            $res = AdminRoles::setCentres($em, (array) ($body['centres'] ?? []));
            if (!empty($res['ok'])) AdminAudit::log('admins', 'admin_centres', $em, 'Centres: ' . ($res['centres'] ? implode(', ', $res['centres']) : 'every centre'));
            json_out($res, !empty($res['ok']) ? 200 : 422);
        }
        case 'admin_remove': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $res = AdminRoles::revoke((string) ($body['email'] ?? ''), av_admin_actor());
            if (!empty($res['ok'])) AdminAudit::log('admins', 'admin_removed', (string) ($body['email'] ?? ''), 'Revoked admin access');
            json_out($res, !empty($res['ok']) ? 200 : (!empty($res['held']) ? 202 : 422));
        }
        /* ════ Privacy requests (audit L6, lib/PrivacyRequests.php) ════ */
        /* ── Member messages (lib/Engage.php) ── */
        case 'engage_overview': {
            $week = Engage::digestWeek();
            json_out(['ok' => true, 'queue' => Engage::queue(), 'channels' => EngageChannels::status(), 'measures' => Engage::measures(30),
                      'digest' => Engage::digest($week), 'digest_week' => $week, 'digests' => Engage::digests(6), 'me' => av_admin_actor(),
                      'can_test' => in_array($role, ['admin', 'superadmin'], true)]);
        }
        case 'engage_aff_add': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Engage::addAffirmation((string) ($body['body'] ?? ''), trim((string) ($body['publish_on'] ?? '')), (string) ($body['card_url'] ?? ''), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'engage_aff_edit': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Engage::editAffirmation((int) ($body['id'] ?? 0), (string) ($body['body'] ?? ''), trim((string) ($body['publish_on'] ?? '')), (string) ($body['card_url'] ?? ''), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'engage_aff_approve': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Engage::approveAffirmation((int) ($body['id'] ?? 0), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'engage_aff_retire': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Engage::retireAffirmation((int) ($body['id'] ?? 0), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        /* ── Daily Alignment (lib/Alignment.php, ADR 0062): versions for each focus, approved by a second person ── */
        case 'engage_align':
            json_out(['ok' => true, 'calendar' => Alignment::calendar(14), 'acks' => Alignment::ackCounts(7), 'focuses' => Aspirations::FOCUSES,
                      'variants' => isset($_GET['affirmation_id']) ? Alignment::variantsOf((int) $_GET['affirmation_id']) : [], 'me' => av_admin_actor(),
                      'library' => isset($_GET['affirmation_id'], $_GET['day']) ? Alignment::libraryFor((int) $_GET['affirmation_id'], (string) $_GET['day']) : [],
                      'ai' => class_exists('Collab') && Collab::aiAvailable()]);
        case 'engage_align_schedule': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Alignment::scheduleLibrary((string) ($body['day'] ?? ''), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'engage_align_add':
        case 'engage_align_edit':
        case 'engage_align_approve':
        case 'engage_align_retire':
        case 'engage_align_draft': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $alBy = av_admin_actor();
            $r = match ($action) {
                'engage_align_add'     => Alignment::addVariant((int) ($body['affirmation_id'] ?? 0), (string) ($body['focus'] ?? ''), (array) $body, $alBy),
                'engage_align_edit'    => Alignment::editVariant((int) ($body['id'] ?? 0), (array) $body, $alBy),
                'engage_align_approve' => Alignment::approveVariant((int) ($body['id'] ?? 0), $alBy),
                'engage_align_retire'  => Alignment::retireVariant((int) ($body['id'] ?? 0), $alBy),
                default                => Alignment::draftVariants((int) ($body['affirmation_id'] ?? 0), $alBy, array_map('strval', (array) ($body['skip'] ?? []))),
            };
            json_out($r, $r['ok'] ? 200 : match ((string) ($r['code'] ?? '')) { 'own' => 403, 'not_found' => 404, 'ai_off' => 503, default => 422 });
        }
        case 'engage_digest_build': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Engage::buildDigest((string) ($body['week'] ?? Engage::digestWeek()));
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'engage_digest_edit': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Engage::editDigest((int) ($body['id'] ?? 0), (string) ($body['subject'] ?? ''), (string) ($body['intro'] ?? ''), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'engage_digest_approve': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Engage::approveDigest((int) ($body['id'] ?? 0), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        /* Lists, broadcasts, levels, limits and the seasons ahead (lib/EngageLists.php, EngageBroadcasts.php, EngageLevels.php, EngageGuard.php). */
        case 'engage_more': {
            $lists = array_map(static fn($l) => $l + ['count' => count(EngageLists::members((int) $l['id']))], EngageLists::all());
            $bcs = EngageBroadcasts::all(30);
            $camps = array_map(static fn($c) => $c + ['results' => EngageSmart::campaignResults((int) $c['id'])], EngageCampaigns::all(10));
            json_out(['ok' => true, 'lists' => $lists, 'broadcasts' => $bcs, 'campaigns' => $camps, 'results' => (object) EngageSmart::results(array_column($bcs, 'id')), 'exits' => EngageSmart::EXITS, 'levels' => EngageLevels::counts(), 'labels' => EngageLevels::LABELS,
                      'policy' => EngageLevels::POLICY, 'limits' => EngageGuard::usage(), 'seasons' => EngageLibrary::upcoming(Engage::hqToday(), 60),
                      'ai' => EngageAi::mode(), 'ai_ready' => EngageAi::available(), 'delivery' => Engage::deliveryMode(), 'me' => av_admin_actor(),
                      'can_template' => in_array($role, ['admin', 'superadmin'], true)]);
        }
        case 'engage_list_save': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = EngageLists::save((int) ($body['id'] ?? 0), $body, av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'engage_list_delete': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = EngageLists::delete((int) ($body['id'] ?? 0), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'engage_bcast_save': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = EngageBroadcasts::save((int) ($body['id'] ?? 0), $body, av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'engage_tpl_list': {
            json_out(['ok' => true, 'templates' => (object) EngageTemplates::all()]);
        }
        case 'engage_tpl_save': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = EngageTemplates::save((int) ($body['id'] ?? 0), $body, av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'engage_tpl_retire': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = EngageTemplates::retire((int) ($body['id'] ?? 0), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'engage_camp_draft': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            if (!av_rate_ok('engage_ai_' . av_admin_actor(), 20, 3600)) json_out(['ok' => false, 'error' => 'That is a lot of AI requests: try again in a while.'], 429);
            $r = EngageCampaigns::draft($body, av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'engage_bc_preview': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $p = EngageBroadcasts::preview(is_array($body) ? $body : []);
            json_out($p, empty($p['ok']) ? 422 : 200);
        }
        case 'engage_list_ai': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            if (!av_rate_ok('engage_ai_' . av_admin_actor(), 20, 3600)) json_out(['ok' => false, 'error' => 'That is a lot of AI requests: try again in a while.'], 429);
            $a = EngageAi::audience((string) ($body['words'] ?? ''));
            if (empty($a['ok'])) json_out($a, 422);
            $p = EngageLists::preview((array) $a['rules']);
            json_out(['ok' => (bool) $p['ok'], 'error' => $p['error'] ?? '', 'name' => $a['name'], 'explain' => $a['explain'], 'cannot' => $a['cannot'],
                      'rules' => $p['rules'], 'count' => $p['count'] ?? 0, 'sample' => $p['sample'] ?? []], $p['ok'] ? 200 : 422);
        }
        case 'engage_camp_approve': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = EngageCampaigns::approve((int) ($body['id'] ?? 0), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'engage_camp_cancel': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = EngageCampaigns::cancel((int) ($body['id'] ?? 0), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'engage_bcast_approve': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = EngageBroadcasts::approve((int) ($body['id'] ?? 0), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'engage_bcast_cancel': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = EngageBroadcasts::cancel((int) ($body['id'] ?? 0), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'engage_ai_draft': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            if (!av_rate_ok('engage_ai_' . av_admin_actor(), 20, 3600)) json_out(['ok' => false, 'error' => 'That is a lot of AI requests: try again in a while.'], 429);
            $r = EngageAi::draftAffirmations((int) ($body['n'] ?? 5), trim((string) ($body['theme'] ?? '')), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'engage_ai_rework': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            if (!av_rate_ok('engage_ai_' . av_admin_actor(), 20, 3600)) json_out(['ok' => false, 'error' => 'That is a lot of AI requests: try again in a while.'], 429);
            $r = EngageAi::rework((string) ($body['text'] ?? ''), (string) ($body['channel'] ?? 'email'), (string) ($body['goal'] ?? 'clearer'));
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'engage_ai_digest': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            if (!av_rate_ok('engage_ai_' . av_admin_actor(), 20, 3600)) json_out(['ok' => false, 'error' => 'That is a lot of AI requests: try again in a while.'], 429);
            $d = Engage::digest((string) ($body['week'] ?? Engage::digestWeek()));
            if (!$d) json_out(['ok' => false, 'error' => 'Start this week’s digest first.'], 422);
            $r = EngageAi::digestNote($d);
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'engage_ai_schedule': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $from = (string) ($body['from'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || $from < Engage::hqToday()) $from = Engage::hqToday();
            json_out(EngageAi::schedule((int) ($body['list_id'] ?? 0), $from));
        }
        case 'engage_fill': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = EngageLibrary::fill(max(1, min(30, (int) ($body['days'] ?? 14))), av_admin_actor());
            json_out($r, !empty($r['ok']) ? 200 : 422);
        }
        /* Create the WhatsApp template through Kapso; Meta reviews it. Admins only: it changes the WhatsApp account. */
        /* All templates to Meta for review, and Meta's decisions (lib/EngageTemplates.php). Admins only: it reaches Meta. */
        case 'engage_meta_list': {
            json_out(['ok' => true, 'items' => EngageTemplates::metaList()]);
        }
        case 'engage_meta_submit_all': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $skipNames = array_slice(array_values(array_filter((array) ($body['skip'] ?? []), 'is_string')), 0, 200);
            $r = EngageTemplates::submitAllToMeta(av_admin_actor(), null, $skipNames);
            /* 200 even when Meta or Kapso said no: the reasons are in the body, and a host
               swaps a 5xx for its own error page, which loses them. */
            json_out($r + ['items' => EngageTemplates::metaList()]);
        }
        case 'engage_meta_status': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = EngageTemplates::refreshMetaStatus(av_admin_actor());
            json_out($r + ['items' => EngageTemplates::metaList()]);
        }
        case 'engage_wa_template': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = EngageChannels::createTemplate();
            AdminAudit::log('engage', 'wa_template', '', $r['ok'] ? 'sent to Meta for review: ' . $r['status'] : 'failed: ' . $r['error']);
            json_out($r);   /* 200 with the reason: a host swaps a 502 for its own page */
        }
        /* ── Form protection (lib/FormGuard.php) ── */
        case 'fg_overview': {
            json_out(['ok' => true, 'stats' => FormGuard::stats(7), 'held' => FormGuard::events('held', 100), 'recent' => FormGuard::events('', 60),
                      'blocks' => FormGuard::blocks(), 'kinds' => FormGuard::KINDS, 'turnstile' => FormGuard::publicConfig()['turnstile'] !== '', 'my_ip' => FormGuard::ip()]);
        }
        case 'fg_block': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = FormGuard::block((string) ($body['kind'] ?? ''), (string) ($body['value'] ?? ''), (string) ($body['note'] ?? ''), av_admin_actor(), (string) ($body['expires'] ?? ''));
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'fg_unblock': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = FormGuard::unblock((int) ($body['id'] ?? 0), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'fg_release': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = FormGuard::release((int) ($body['id'] ?? 0), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'fg_discard': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = FormGuard::discard((int) ($body['id'] ?? 0), av_admin_actor(), (string) ($body['block'] ?? ''));
            json_out($r, $r['ok'] ? 200 : 422);
        }
        /* One message to a number or address the admin types, to check a channel's keys work. Logged; never to members in bulk. */
        case 'engage_test': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $ch = (string) ($body['channel'] ?? '');
            $to = trim((string) ($body['to'] ?? ''));
            if (!in_array($ch, ['email', 'sms', 'whatsapp'], true)) json_out(['ok' => false, 'error' => 'Choose email, SMS or WhatsApp.'], 422);
            if (!EngageChannels::available($ch)) json_out(['ok' => false, 'error' => 'That channel is not set up yet: add its keys in System → Member messages.'], 422);
            if ($ch === 'email' ? !filter_var($to, FILTER_VALIDATE_EMAIL) : EngageChannels::e164($to) === null) json_out(['ok' => false, 'error' => $ch === 'email' ? 'Type an email address.' : 'Type a phone number, like 0803 123 4567 or +44 7700 900123.'], 422);
            $r = EngageChannels::send($ch, ['title' => 'Afrovanguard test message', 'text' => 'This is a test from the Studio. If you can read it, ' . $ch . ' works.',
                'email' => $to, 'phone' => $to, 'kind' => 'engage_test', 'url' => defined('SITE_URL') ? rtrim(SITE_URL, '/') . '/portal/' : '']);
            AdminAudit::log('engage', 'test', $ch, ($r['ok'] ? 'sent via ' : 'failed via ') . $r['provider'] . ($r['error'] !== '' ? ': ' . $r['error'] : ''));
            json_out(['ok' => $r['ok'], 'provider' => $r['provider'], 'error' => $r['ok'] ? '' : $r['error'], 'ref' => $ch === 'whatsapp' ? (string) $r['ref'] : '']);   /* 200 with the reason, as above */
        }
        /* Accepted is not delivered (ADR 0164): what Meta did with one WhatsApp after it said yes. */
        case 'engage_wa_check': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = EngageChannels::waDelivery((string) ($body['id'] ?? ''));
            AdminAudit::log('engage', 'wa_check', 'whatsapp', $r['ok'] ? ($r['status'] . ($r['code'] !== '' ? ' ' . $r['code'] : '')) : ('not checked: ' . $r['error']));
            json_out($r);
        }
        /* How many members WhatsApp can reach, and why not the rest (ADR 0165). Counts only. */
        case 'engage_wa_reach': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Engage::waReach();
            AdminAudit::log('engage', 'wa_reach', 'whatsapp', $r['reachable'] . ' of ' . $r['members'] . ' reachable');
            json_out(['ok' => true, 'ready' => EngageChannels::whatsappReady()] + $r);
        }
        /* The WhatsApp messages Meta refused to deliver, from Kapso's record, with what each code means. */
        case 'engage_wa_failures': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = EngageChannels::waFailures(20);
            AdminAudit::log('engage', 'wa_failures', 'whatsapp', $r['ok'] ? count($r['items']) . ' failed' : ('not read: ' . $r['error']));
            json_out($r);
        }

        /* What Kapso counted this month, and where it went (ADR 0169). Masked numbers only. */
        case 'engage_wa_usage': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = EngageChannels::waUsage();
            AdminAudit::log('engage', 'wa_usage', 'whatsapp', $r['ok'] ? $r['total'] . ' messages this month' : ('not read: ' . $r['error']));
            json_out($r);
        }

        case 'privacy_list': {
            $st = (string) ($_GET['status'] ?? 'open');
            json_out(['ok' => true, 'items' => PrivacyRequests::list(in_array($st, ['open', 'closed', 'all'], true) ? $st : 'open'), 'kinds' => PrivacyRequests::KINDS, 'due_days' => PrivacyRequests::DUE_DAYS,
                      'can_erase' => $role === 'superadmin']);
        }
        case 'privacy_open': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $res = PrivacyRequests::open((int) ($body['user_id'] ?? 0), (string) ($body['kind'] ?? ''), (string) ($body['detail'] ?? ''), av_admin_actor());
            json_out($res, !empty($res['ok']) ? 200 : 422);
        }
        case 'privacy_close': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $res = PrivacyRequests::close((int) ($body['id'] ?? 0), (string) ($body['outcome'] ?? ''), (string) ($body['note'] ?? ''), av_admin_actor());
            json_out($res, !empty($res['ok']) ? 200 : 422);
        }
        /* A copy made by staff for a member who asked another way (letter, email): audited, attached to their request. */
        case 'privacy_export': {
            $r = PrivacyRequests::get((int) ($_GET['id'] ?? 0));
            if (!$r || $r['kind'] !== 'access' || $r['status'] !== 'open') json_out(['ok' => false, 'error' => 'Open a copy-of-data request for the member first.'], 422);
            $x = PrivacyRequests::export($r['user_id']);
            if (empty($x['ok'])) json_out($x, 404);
            AdminAudit::log('privacy', 'privacy_export_staff', 'privacy#' . $r['id'], 'A copy of member #' . $r['user_id'] . '\'s data was made by staff for their request.');
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="member-' . $r['user_id'] . '-data.json"');
            echo json_encode($x['export'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            exit;
        }
        case 'privacy_erase': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $res = PrivacyRequests::erase((int) ($body['id'] ?? 0), av_admin_actor());
            json_out($res, !empty($res['ok']) ? 200 : (!empty($res['held']) ? 202 : 422));
        }

        /* ════ Access review and cover while away (audit L6, lib/AccessReview.php) ════ */
        case 'access_review':
            json_out(['ok' => true, 'away' => AccessReview::awayList(), 'dormant_days' => AccessReview::DORMANT_DAYS, 'mfa_days' => AccessReview::MFA_STALE_DAYS] + AccessReview::report());
        case 'access_attest': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $res = AccessReview::attest((string) ($body['email'] ?? ''), (string) ($body['decision'] ?? ''), (string) ($body['note'] ?? ''), av_admin_actor());
            json_out($res, !empty($res['ok']) ? 200 : (!empty($res['held']) ? 202 : 422));
        }
        /* Anyone on the team sets their own cover; a Super Admin sets anybody's (checked inside). */
        case 'away_list':
            json_out(['ok' => true, 'away' => AccessReview::awayList(), 'team' => array_values(array_map(static fn($a) => (string) $a['email'], array_filter(AdminRoles::list(), static fn($a) => !empty($a['valid'])))), 'me' => AdminRoles::email()]);
        case 'away_set': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $res = AccessReview::setAway((string) ($body['email'] ?? AdminRoles::email()), (string) ($body['delegate'] ?? ''), (string) ($body['from'] ?? ''), (string) ($body['to'] ?? ''), (string) ($body['note'] ?? ''), av_admin_actor());
            json_out($res, !empty($res['ok']) ? 200 : (($res['code'] ?? '') === 'forbidden' ? 403 : 422));
        }
        case 'away_end': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $res = AccessReview::endAway((int) ($body['id'] ?? 0), av_admin_actor());
            json_out($res, !empty($res['ok']) ? 200 : (($res['code'] ?? '') === 'forbidden' ? 403 : 422));
        }

        /* A lost authenticator. Super Admin only, and never your own: resetting
           your own factor from a session that has already passed it is the
           enrolment hole wearing a different hat (lib/AdminMfa). */
        case 'mfa_reset': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $res = AdminMfa::reset((string) ($body['email'] ?? ''), av_admin_actor());
            json_out($res, !empty($res['ok']) ? 200 : (($res['code'] ?? '') === 'own_account' ? 403 : 422));
        }

        // ---- Database: status + browser-based migration (superadmin) ----
        // Shared cPanel has no SSH/cron, so the SQLite → MySQL/Postgres cutover
        // (normally db/migrate.php on the CLI) is exposed here. Superadmin-only,
        // CSRF-protected; credentials are used for this request and shown back as
        // an .env snippet to paste — never written to disk from the browser.
        case 'db_status': {
            require_once AV_ROOT . '/lib/Migrator.php';
            $src = Database::pdo();
            $counts = []; $total = 0;
            /* allTables(), not ORDER: ORDER is a hand-written list of 25 and
               this database has 32, so the screen that tells an operator what
               is about to be migrated was leaving ten tables out of the count
               — av_settings among them. */
            foreach (Migrator::allTables($src) as $t) {
                if (Migrator::tableExists($src, $t)) { $n = Migrator::count($src, $t); $counts[$t] = $n; $total += $n; }
            }
            $driver = Database::driver();
            json_out([
                'ok'         => true,
                'driver'     => $driver,
                'is_sqlite'  => $driver === 'sqlite',
                'db'         => $driver === 'sqlite' ? basename((string) (defined('AV_DB_PATH') ? AV_DB_PATH : '')) : (string) (getenv('AV_DB_NAME') ?: ''),
                'tables'     => $counts,
                'total_rows' => $total,
                /* Whether the site was switched from here, and whether the host's own settings choose instead. */
                'switch'     => DbSwitch::status(),
                'fell_back'  => Database::fellBack(),
            ]);
        }
        /* ── Switch the site onto the database it was copied to (lib/DbSwitch) ──
           The migration fills the target and stops; on a host with no shell
           there was then no way to use it. This checks the target holds what
           this site holds, copies rows added since the copy, and only then
           points the site at it. db_switch_back returns it to SQLite. */
        case 'db_switch': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_once AV_ROOT . '/lib/Migrator.php';
            require_once AV_ROOT . '/lib/DbMigrateJob.php';
            $conf = ['driver' => strtolower(trim((string) ($body['driver'] ?? 'mysql'))),
                     'host' => (string) ($body['host'] ?? ''), 'port' => (string) ($body['port'] ?? ''),
                     'name' => (string) ($body['name'] ?? ''), 'user' => (string) ($body['user'] ?? ''),
                     'pass' => (string) ($body['pass'] ?? '')];
            if (!in_array($conf['driver'], ['mysql', 'pgsql'], true)) json_out(['ok' => false, 'error' => 'Choose a MySQL or PostgreSQL database.'], 422);
            $sw = DbSwitch::status();
            if ($sw['host_chose']) json_out(['ok' => false, 'error' => 'Your hosting settings (.env or the server) already choose the database, and they win over a switch made here. Change them there instead.'], 409);
            if (Database::fellBack() !== null) json_out(['ok' => false, 'error' => 'The site is on its fallback copy because ' . strtoupper((string) Database::fellBack()) . ' could not be reached. Fix that connection first.'], 409);
            if (Database::driver() !== 'sqlite') json_out(['ok' => false, 'error' => 'The site is already on ' . strtoupper(Database::driver()) . '.'], 409);
            if (!$sw['can_write']) json_out(['ok' => false, 'error' => 'This host does not let the site save its own settings, so it cannot switch itself. Add these lines to .env by hand instead.'], 409);
            try { $dst = DbMigrateJob::connect($conf); }
            catch (Throwable $e) { json_out(['ok' => false, 'error' => 'Could not connect: ' . $e->getMessage()], 502); }
            $src = Database::pdo();
            $label = DbMigrateJob::label($conf);
            /* Rows added to this site since the copy finished, copied across, then
               every table checked. A live site can gain a row between the two, so
               up to three rounds before refusing. */
            $added = 0; $v = ['ok' => false, 'tables' => []];
            for ($round = 0; $round < 3; $round++) {
                if (DbMigrateJob::reopenForNewRows($label)) {
                    try {
                        $before = array_sum(array_map(static fn($t) => (int) $t['copied'], (DbMigrateJob::state()['tables'] ?? [])));
                        $job = DbMigrateJob::step($src, $dst, 15.0, $label);
                        if (($job['phase'] ?? '') !== 'done') json_out(['ok' => false, 'error' => 'Too many new rows to copy in one go. Press Switch again to carry on.'], 409);
                        $added += array_sum(array_map(static fn($t) => (int) $t['copied'], $job['tables'])) - $before;
                    } catch (Throwable $e) { json_out(['ok' => false, 'error' => 'Copying the newest rows failed: ' . $e->getMessage()], 422); }
                }
                $v = DbMigrateJob::verify($src, $dst);
                if (!empty($v['ok'])) break;
            }
            /* Every table must hold what this site holds. */
            if (empty($v['ok'])) {
                $bad = array_values(array_filter($v['tables'] ?? [], static fn($r) => empty($r['ok'])));
                json_out(['ok' => false, 'error' => count($bad) . ' table(s) in ' . $label . ' do not match this site (' . implode(', ', array_slice(array_map(static fn($r) => $r['table'], $bad), 0, 6))
                    . '). Copy the data again (tick “Replace target tables”), then switch.', 'verify' => $v], 409);
            }
            try {
                DbSwitch::write($conf, function_exists('av_admin_actor') ? av_admin_actor() : 'admin');
            } catch (Throwable $e) { json_out(['ok' => false, 'error' => $e->getMessage()], 500); }
            $note = 'switched from SQLite' . ($added ? "; $added newest rows copied first" : '') . '; every table matched';
            AdminAudit::log('database', 'db_switch', $label, $note);
            /* …and in the database the site now runs on, where the next person to
               ask "who moved the site, and when?" will be looking. */
            try {
                $dst->prepare('INSERT INTO lms_audit (actor, action, target, detail, ip, area, undone) VALUES (?,?,?,?,?,?,0)')
                    ->execute([function_exists('av_admin_actor') ? av_admin_actor() : 'admin', 'db_switch', mb_substr($label, 0, 300), $note, function_exists('av_client_ip') ? av_client_ip() : '', 'database']);
            } catch (Throwable $e) { error_log('[db-switch] audit on target: ' . $e->getMessage()); }
            json_out(['ok' => true, 'target' => DbSwitch::label($conf), 'added' => $added, 'tables' => count($v['tables'] ?? [])]);
        }
        case 'db_switch_back': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $sw = DbSwitch::status();
            if (!$sw['saved']) json_out(['ok' => false, 'error' => 'This site was not switched from here, so there is nothing to switch back.'], 409);
            try { $was = DbSwitch::clear(); } catch (Throwable $e) { json_out(['ok' => false, 'error' => $e->getMessage()], 500); }
            AdminAudit::log('database', 'db_switch_back', $was, 'back to the SQLite file');
            /* …and in the SQLite file the site runs on from the next request. */
            try {
                $sq = new PDO('sqlite:' . AV_DB_PATH, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $sq->prepare('INSERT INTO lms_audit (actor, action, target, detail, ip, area, undone) VALUES (?,?,?,?,?,?,0)')
                    ->execute([function_exists('av_admin_actor') ? av_admin_actor() : 'admin', 'db_switch_back', mb_substr($was, 0, 300), 'back to the SQLite file', function_exists('av_client_ip') ? av_client_ip() : '', 'database']);
            } catch (Throwable $e) { error_log('[db-switch] audit on SQLite: ' . $e->getMessage()); }
            json_out(['ok' => true, 'was' => $was]);
        }
        /* ── Resumable migration (lib/DbMigrateJob) ────────────────────────
           db_migrate below copies everything in ONE request. A shared host
           stops a request at 30s, so for any real dataset it dies part-way,
           leaves the target half-filled, and every retry is then refused
           because the target is no longer empty — the loop a migration gets
           stuck in. These do the same work a slice at a time, and the job
           remembers where it got to.

           The target password is re-sent with each call and never stored. */
        case 'db_job_state': {
            require_once AV_ROOT . '/lib/Migrator.php';
            require_once AV_ROOT . '/lib/DbMigrateJob.php';
            json_out(['ok' => true, 'job' => DbMigrateJob::state()]);
        }
        case 'db_job_cancel': {
            require_once AV_ROOT . '/lib/Migrator.php';
            require_once AV_ROOT . '/lib/DbMigrateJob.php';
            DbMigrateJob::reset();
            AdminAudit::log('database', 'db_job_cancel', '', 'migration job discarded');
            json_out(['ok' => true]);
        }
        case 'db_job_plan':
        case 'db_job_begin':
        case 'db_job_step':
        case 'db_job_verify': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_once AV_ROOT . '/lib/Migrator.php';
            require_once AV_ROOT . '/lib/DbMigrateJob.php';
            $conf = ['driver' => strtolower(trim((string) ($body['driver'] ?? 'mysql'))),
                     'host' => (string) ($body['host'] ?? ''), 'port' => (string) ($body['port'] ?? ''),
                     'name' => (string) ($body['name'] ?? ''), 'user' => (string) ($body['user'] ?? ''),
                     'pass' => (string) ($body['pass'] ?? '')];
            if (!in_array($conf['driver'], ['mysql', 'pgsql'], true)) {
                json_out(['ok' => false, 'error' => 'Choose a MySQL or PostgreSQL target.'], 422);
            }
            if (Database::driver() !== 'sqlite') {
                json_out(['ok' => false, 'error' => 'This site is already running on '
                    . strtoupper(Database::driver()) . '. There is nothing to move.'], 422);
            }
            /* Running on SQLite because the configured server database is DOWN is
               not running on SQLite: the file is a stale fallback, and a replace
               copy from it would empty the live database and refill it with old
               rows. Never move data out of a fallback. */
            if (Database::fellBack() !== null) {
                json_out(['ok' => false, 'error' => 'The site is on its fallback copy because ' . strtoupper((string) Database::fellBack())
                    . ' could not be reached. Nothing is moved from a fallback: fix the connection first.'], 409);
            }
            try { $dst = DbMigrateJob::connect($conf); }
            catch (Throwable $e) { json_out(['ok' => false, 'error' => 'Could not connect: ' . $e->getMessage()], 502); }
            $src = Database::pdo();

            try {
                if ($action === 'db_job_plan') {
                    json_out(['ok' => true, 'target' => DbMigrateJob::label($conf), 'plan' => DbMigrateJob::plan($src, $dst)]);
                }
                if ($action === 'db_job_begin') {
                    $applied = !empty($body['apply_schema'])
                        ? DbMigrateJob::applySchema($dst, $conf['driver']) : 0;
                    $job = DbMigrateJob::begin($src, $dst, $conf, !empty($body['replace']));
                    AdminAudit::log('database', 'db_job_begin', DbMigrateJob::label($conf),
                        count($job['tables']) . ' tables' . ($applied ? ", schema applied ($applied stmts)" : ''));
                    json_out(['ok' => true, 'applied' => $applied, 'job' => $job]);
                }
                if ($action === 'db_job_step') {
                    $job = DbMigrateJob::step($src, $dst, (float) ($body['budget'] ?? 10), DbMigrateJob::label($conf));
                    if (($job['phase'] ?? '') === 'done') {
                        AdminAudit::log('database', 'db_job_done', (string) ($job['target'] ?? ''),
                            array_sum(array_map(static fn($t) => (int) $t['copied'], $job['tables'])) . ' rows copied');
                    }
                    json_out(['ok' => ($job['phase'] ?? '') !== 'error', 'job' => $job]);
                }
                $v = DbMigrateJob::verify($src, $dst);
                AdminAudit::log('database', 'db_job_verify', DbMigrateJob::label($conf), $v['ok'] ? 'counts match' : 'MISMATCH');
                json_out(['ok' => true, 'verify' => $v]);
            } catch (Throwable $e) {
                json_out(['ok' => false, 'error' => $e->getMessage()], 422);
            }
        }
        case 'db_test':
        case 'db_migrate': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_once AV_ROOT . '/lib/Migrator.php';
            $to   = strtolower(trim((string) ($body['driver'] ?? '')));
            if (!in_array($to, ['mysql', 'pgsql'], true)) json_out(['ok' => false, 'error' => 'Choose a MySQL or PostgreSQL target.'], 422);
            if ($action === 'db_migrate' && Database::fellBack() !== null) {
                json_out(['ok' => false, 'error' => 'The site is on its fallback copy because ' . strtoupper((string) Database::fellBack())
                    . ' could not be reached. Nothing is moved from a fallback: fix the connection first.'], 409);
            }
            $host = trim((string) ($body['host'] ?? '')) ?: '127.0.0.1';
            $port = trim((string) ($body['port'] ?? '')) ?: ($to === 'pgsql' ? '5432' : '3306');
            $name = trim((string) ($body['name'] ?? ''));
            $user = trim((string) ($body['user'] ?? ''));
            $pass = (string) ($body['pass'] ?? '');
            if ($name === '') json_out(['ok' => false, 'error' => 'A target database name is required.'], 422);
            $dsn = $to === 'pgsql'
                ? "pgsql:host=$host;port=$port;dbname=$name"
                : "mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4";
            try {
                $target = new PDO($dsn, $user ?: null, $pass !== '' ? $pass : null,
                    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 8]);
            } catch (Throwable $e) {
                json_out(['ok' => false, 'error' => 'Could not connect: ' . $e->getMessage()], 502);
            }
            $version = '';
            try { $version = (string) $target->query('SELECT version()')->fetchColumn(); } catch (Throwable $e) {}

            if ($action === 'db_test') {
                json_out(['ok' => true, 'connected' => true, 'driver' => $to, 'server' => $version]);
            }

            // ---- db_migrate: optional schema apply, then verified copy ----
            $applySchema = !empty($body['apply_schema']);
            $truncate    = !empty($body['truncate']);
            $dryRun      = !empty($body['dry_run']);
            $log = '';
            $append = function (string $m) use (&$log) { $log .= $m; };

            $appliedStmts = 0;
            if ($applySchema && !$dryRun) {
                $file = AV_ROOT . "/db/schema.$to.sql";
                if (!is_file($file)) json_out(['ok' => false, 'error' => "Schema file missing: db/schema.$to.sql"], 500);
                $sql = preg_replace('/--[^\n]*/', '', (string) file_get_contents($file));
                if ($to === 'mysql') $sql = Database::mysqlDdl((string) $sql);   // strict MySQL 8 refuses a literal TEXT default
                /* "Already there" is not a failure. MySQL has no
                   CREATE INDEX IF NOT EXISTS, so re-applying this schema always
                   raises 1061 Duplicate key name on the first index — and this
                   loop aborted the entire migration on it, which made a second
                   attempt impossible once the tables existed. */
                $skipped = 0;
                foreach (array_filter(array_map('trim', explode(';', (string) $sql))) as $stmt) {
                    try { $target->exec($stmt); $appliedStmts++; }
                    catch (Throwable $e) {
                        if (Database::isBenignSchemaError($e)) { $skipped++; continue; }
                        json_out(['ok' => false, 'error' => 'Schema step failed: ' . $e->getMessage(), 'log' => $log], 500);
                    }
                }
                $append("Applied db/schema.$to.sql ($appliedStmts statements"
                    . ($skipped ? ", $skipped already there" : '') . ")\n");
                require_once AV_ROOT . '/lib/workspace.php';
                require_once AV_ROOT . '/lib/celebrations.php';
                require_once AV_ROOT . '/lib/people.php';
                try {
                    Database::ensureMetaOn($target);
                    av_communities_ensure($target);
                    av_celebrations_ensure($target);
                    av_team_ensure($target);
                } catch (Throwable $e) { json_out(['ok' => false, 'error' => 'Auxiliary tables: ' . $e->getMessage(), 'log' => $log], 500); }
            }

            $src = Database::pdo();
            try {
                $report = Migrator::migrate($src, $target, ['dryRun' => $dryRun, 'truncate' => $truncate, 'log' => $append]);
            } catch (Throwable $e) {
                json_out(['ok' => false, 'error' => $e->getMessage(), 'log' => $log], 422);
            }
            $rows = array_sum(array_map(fn($r) => (int) $r['copied'], $report));
            $bad  = array_keys(array_filter($report, fn($r) => empty($r['ok'])));

            if (!$dryRun) {
                AdminAudit::log('database', 'db_migrate', $to . ':' . $name,
                    $rows . ' rows → ' . strtoupper($to) . ' @ ' . $host . ($bad ? ' (mismatch: ' . implode(',', $bad) . ')' : ' ✓'));
            }
            $env = "AV_DB_DRIVER=$to\nAV_DB_HOST=$host\nAV_DB_PORT=$port\nAV_DB_NAME=$name\nAV_DB_USER=$user\nAV_DB_PASS=" . ($pass !== '' ? 'your-password' : '');
            json_out([
                'ok'       => empty($bad),
                'dry_run'  => $dryRun,
                'report'   => $report,
                'rows'     => $rows,
                'tables'   => count($report),
                'mismatch' => $bad,
                'applied'  => $appliedStmts,
                'server'   => $version,
                'env'      => $env,
                'log'      => $log,
                'note'     => $dryRun
                    ? 'Dry run — nothing was written. Uncheck “Dry run”, then Migrate, to copy the data.'
                    : (empty($bad)
                        ? 'Migration complete — every table’s row count was verified. Paste the settings below into your .env (set AV_DB_PASS to the real password) to switch the site to ' . strtoupper($to) . '.'
                        : 'Some tables did not match. Review the log; you can re-run with “Replace target tables” to overwrite.'),
            ]);
        }

        // ---- Design Studio: site brand / accent colours (superadmin) ----
        // Stored as JSON in app_meta; render_head() injects a validated :root
        // override so every dynamic surface (portal, diary, academy, community,
        // admin) follows the brand. Additive + reversible — clearing restores
        // the built-in gold.
        case 'brand_get': {
            $raw = Database::metaGet('brand_theme');
            $b = $raw ? json_decode($raw, true) : null;
            json_out([
                'ok'       => true,
                'brand'    => is_array($b) ? $b : null,
                'defaults' => ['accent' => '#f3b416', 'accent_deep' => '#8f6606'],
            ]);
        }
        case 'brand_save': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $hex = static fn($v) => (is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v)) ? strtolower($v) : null;
            if (!empty($body['reset'])) {
                Database::metaSet('brand_theme', '');
                AdminAudit::log('design', 'brand_reset', 'brand', 'Reset to the default gold palette');
                json_out(['ok' => true, 'brand' => null]);
            }
            $a = $hex($body['accent'] ?? null);
            $d = $hex($body['accent_deep'] ?? null);
            if (!$a) json_out(['ok' => false, 'error' => 'Pick a valid accent colour (#rrggbb).'], 422);
            $brand = ['accent' => $a, 'accent_deep' => $d ?: $a];
            Database::metaSet('brand_theme', json_encode($brand));
            AdminAudit::log('design', 'brand_save', 'brand', 'Accent ' . $a . ' / ' . $brand['accent_deep']);
            json_out(['ok' => true, 'brand' => $brand]);
        }

        // ---- NextGen Vanguard programme page (admin-editable content + plans) ----
        // The whole /academy/ngv/ page is DB-driven; these read/write the JSON
        // content document (lib/Ngv.php → app_meta). Available to any admin role.
        case 'ngv_get':
            json_out(['ok' => true, 'content' => Ngv::get(), 'defaults' => Ngv::defaults(), 'has_previous' => Ngv::hasPrevious()]);
        case 'ngv_save': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $patch = is_array($body['content'] ?? null) ? $body['content'] : $body;
            if (!$patch) json_out(['ok' => false, 'error' => 'Nothing to save.'], 422);
            $was = Ngv::get();
            $saved = Ngv::save($patch);
            /* Old → new for every field that moved — the fees among them (audit L6). */
            $chg = array_slice(SettingsHistory::diff($was, Ngv::get()), 0, 40);
            AdminAudit::log('content', 'ngv_save', 'ngv', 'NextGen Vanguard page updated' . (empty($saved['enabled']) ? ' (hidden)' : '') . ' — ' . count($chg) . ' field' . (count($chg) === 1 ? '' : 's') . ' changed', null, null,
                $chg ? array_combine(array_map(static fn($c) => $c['path'], $chg), array_map(static fn($c) => ['from' => $c['from'], 'to' => $c['to']], $chg)) : []);
            json_out(['ok' => true, 'content' => $saved]);
        }
        case 'ngv_reset': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            AdminAudit::log('content', 'ngv_reset', 'ngv', 'NextGen Vanguard page reset to defaults');
            json_out(['ok' => true, 'content' => Ngv::reset(), 'has_previous' => Ngv::hasPrevious()]);
        }
        case 'ngv_restore': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $restored = Ngv::restorePrevious();
            if ($restored === null) json_out(['ok' => false, 'error' => 'No previous version to restore.'], 404);
            AdminAudit::log('content', 'ngv_restore', 'ngv', 'NextGen Vanguard page restored to previous version');
            json_out(['ok' => true, 'content' => $restored, 'has_previous' => Ngv::hasPrevious()]);
        }

        /* ════ Settings history (audit L6, lib/SettingsHistory.php) — Super Admin, gated above ════ */
        case 'ngv_history': {
            $area = (string) ($_GET['area'] ?? 'ngv_page');
            if (!isset(SettingsHistory::AREAS[$area])) json_out(['ok' => false, 'error' => 'No such settings.'], 422);
            json_out(['ok' => true, 'area' => $area, 'areas' => SettingsHistory::AREAS, 'versions' => SettingsHistory::list($area, 100)]);
        }
        case 'ngv_revision': {
            $area = (string) ($_GET['area'] ?? 'ngv_page');
            $r = isset(SettingsHistory::AREAS[$area]) ? SettingsHistory::get((int) ($_GET['id'] ?? 0), $area) : null;
            if (!$r) json_out(['ok' => false, 'error' => 'No such version.'], 404);
            $cur = $area === 'ngv_fines' ? NgvFines::amountsOf(NgvFines::catalogue()) : Ngv::get();
            json_out(['ok' => true, 'version' => array_diff_key($r, ['content' => 1]), 'would_change' => SettingsHistory::diff($cur, $r['content'])]);
        }
        case 'ngv_revision_restore': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $area = (string) ($body['area'] ?? 'ngv_page');
            $id = (int) ($body['id'] ?? 0);
            if ($area === 'ngv_fines') {
                $res = NgvFines::restoreRevision($id, av_admin_actor());
                if (!empty($res['ok']) && empty($res['unchanged'])) AdminAudit::log('ngv', 'ngv_fines_restore', 'ngv:fines', 'Fine amounts brought back to version #' . $id);
                json_out($res, !empty($res['ok']) ? 200 : (!empty($res['held']) ? 202 : 422));
            }
            if ($area !== 'ngv_page') json_out(['ok' => false, 'error' => 'No such settings.'], 422);
            $before = Ngv::get();
            $restored = Ngv::restoreRevision($id);
            if ($restored === null) json_out(['ok' => false, 'error' => 'No such version.'], 404);
            $d = SettingsHistory::diff($before, $restored);
            AdminAudit::log('content', 'ngv_revision_restore', 'ngv', 'NextGen Vanguard page brought back to version #' . $id . ' (' . count($d) . ' change' . (count($d) === 1 ? '' : 's') . ')', null, null,
                array_combine(array_map(static fn($c) => $c['path'], array_slice($d, 0, 40)), array_map(static fn($c) => ['from' => $c['from'], 'to' => $c['to']], array_slice($d, 0, 40))) ?: []);
            json_out(['ok' => true, 'content' => $restored, 'has_previous' => Ngv::hasPrevious()]);
        }

        // ---- Sign-in security policy (superadmin) ----
        case 'auth_policy_get':
            json_out(['ok' => true, 'policy' => AuthPolicy::get(), 'defaults' => AuthPolicy::defaults(), 'google_configured' => GoogleAuth::configured()]);
        case 'auth_policy_save':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            json_out(['ok' => true, 'policy' => AuthPolicy::save(is_array($body['policy'] ?? null) ? $body['policy'] : $body)]);

        /* ---- The rules engine: Afrovanguard's constitution, as data ----
           Every threshold the accountability engine obeys. Superadmin-only:
           these govern promotions and escalations across the whole movement. */
        /* ── Attendance (lib/GateAttendance.php): a day's register, and the settings in their groups ── */
        case 'attendance_get': {
            $day = (string) ($_GET['day'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) $day = function_exists('av_today_tz') ? av_today_tz() : date('Y-m-d');
            $reg = GateAttendance::register($day);
            $reg['rows'] = array_map(static fn($r) => ['member_id' => (int) $r['member_id'], 'name' => (string) ($r['name'] ?? ''), 'status' => (string) $r['status'],
                'late_minutes' => (int) $r['late_minutes'], 'in_at' => (string) $r['in_at'], 'out_at' => (string) $r['out_at'], 'centre' => (string) $r['centre']], $reg['rows']);
            json_out(['ok' => true, 'register' => $reg, 'settings' => GateAttendance::settingsFor($role), 'excuses' => count(GateAttendance::pendingExcuses()),
                      'times' => GateAttendance::resumptionTimes(), 'grace' => GateAttendance::graceMinutes(), 'lateness_on' => GateAttendance::latenessOn()]);
        }
        case 'rules_get':
            json_out(['ok' => true] + AvRules::describe());
        case 'rules_save': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $vals = is_array($body['rules'] ?? null) ? $body['rules'] : [];
            if (!$vals) json_out(['ok' => false, 'error' => 'Nothing to save.'], 422);
            // Undo must restore the previous OVERRIDE state, not the previous
            // resolved value: a rule that was running on its default or on an
            // AV_* env value has no override, and recording the resolved number
            // as "from" would make undo pin it into the database forever.
            $keys      = array_keys($vals);
            $rawBefore = AvRules::rawOverrides($keys);
            $before    = AvRules::all();

            $res = AvRules::save($vals, av_admin_actor());
            if (!$res['ok']) {
                json_out(['ok' => false, 'error' => $res['conflicts']
                    ? implode(' ', $res['conflicts'])
                    : 'Some values were rejected.', 'errors' => $res['errors'], 'conflicts' => $res['conflicts']], 422);
            }

            $after = AvRules::all();
            $changed = [];
            $undoValues = [];
            foreach ($keys as $k) {
                if (($before[$k] ?? null) === ($after[$k] ?? null)) continue;
                $changed[$k] = ['from' => $before[$k] ?? null, 'to' => $after[$k] ?? null];
                // null here means "there was no override" → undo removes it.
                $undoValues[$k] = $rawBefore[$k] ?? null;
            }
            AdminAudit::log('rules', 'rules_saved', implode(',', array_keys($changed)),
                $changed ? 'Changed ' . count($changed) . ' rule(s)' : 'Saved with no effective change',
                $changed ? ['class' => 'AvRules', 'op' => 'save', 'args' => ['values' => $undoValues], 'label' => 'Undo rule change'] : null);
            json_out(['ok' => true, 'changed' => $changed] + AvRules::describe());
        }
        case 'rules_reset': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $key = trim((string) ($body['key'] ?? ''));
            if ($key === '') {
                $prev = AvRules::rawOverrides();
                $r = AvRules::resetAll(av_admin_actor());
                if (!$r['ok']) json_out(['ok' => false, 'error' => 'Could not reset.'], 500);
                AdminAudit::log('rules', 'rules_reset_all', '', 'Reset every rule to its default',
                    $prev ? ['class' => 'AvRules', 'op' => 'save', 'args' => ['values' => $prev], 'label' => 'Restore previous rules'] : null);
            } else {
                $prevRaw = AvRules::rawOverride($key);
                // A reset shifts policy as much as a save, so it obeys the same
                // coherence gate rather than sneaking past it.
                $r = AvRules::resetChecked($key);
                if (!$r['ok']) {
                    json_out(['ok' => false, 'error' => $r['conflicts']
                        ? implode(' ', $r['conflicts'])
                        : 'Unknown rule.', 'conflicts' => $r['conflicts']], 422);
                }
                AdminAudit::log('rules', 'rules_reset', $key, 'Reset ' . $key . ' to its default',
                    $prevRaw !== null ? ['class' => 'AvRules', 'op' => 'save', 'args' => ['values' => [$key => $prevRaw]], 'label' => 'Restore previous value'] : null);
            }
            json_out(['ok' => true] + AvRules::describe());
        }

        /* ---- The knowledge base the assistants are fed ---- */
        case 'kb_list':
            json_out(['ok' => true, 'entries' => AvKnowledge::listAll((string) ($_GET['scope'] ?? '')), 'scopes' => AvKnowledge::SCOPES]);
        case 'kb_save': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $id = (int) ($body['id'] ?? 0);
            $res = AvKnowledge::save($id, $body, av_admin_actor());
            if (!$res['ok']) json_out(['ok' => false, 'error' => $res['error']], 422);
            AdminAudit::log('knowledge', $id > 0 ? 'kb_updated' : 'kb_created', (string) $res['id'],
                trim((string) ($body['title'] ?? '')));
            json_out(['ok' => true, 'id' => $res['id'], 'entries' => AvKnowledge::listAll()]);
        }
        case 'kb_delete': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $id = (int) ($body['id'] ?? 0);
            $prev = AvKnowledge::get($id);
            if (!$prev) json_out(['ok' => false, 'error' => 'That entry no longer exists.'], 404);
            AvKnowledge::remove($id);
            AdminAudit::log('knowledge', 'kb_deleted', (string) $id, $prev['title'],
                ['class' => 'AvKnowledge', 'op' => 'restore', 'args' => ['fields' => $prev], 'label' => 'Restore entry']);
            json_out(['ok' => true, 'entries' => AvKnowledge::listAll()]);
        }

        /* ---- AI prompt templates ---- */
        case 'prompts_list':
            json_out(['ok' => true, 'prompts' => AvPrompts::describe()]);
        case 'prompts_save': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $key = trim((string) ($body['key'] ?? ''));
            $res = AvPrompts::save($key, (string) ($body['text'] ?? ''), av_admin_actor());
            if (!$res['ok']) json_out(['ok' => false, 'error' => $res['error'] ?: 'Unknown prompt.'], 422);
            AdminAudit::log('prompts', $res['cleared'] ? 'prompt_reset' : 'prompt_saved', $key,
                $res['cleared'] ? 'Reverted to the built-in prompt' : 'Edited the prompt');
            json_out(['ok' => true, 'cleared' => $res['cleared'], 'prompts' => AvPrompts::describe()]);
        }
        case 'prompts_reset': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $key = trim((string) ($body['key'] ?? ''));
            if (!AvPrompts::reset($key)) json_out(['ok' => false, 'error' => 'Unknown prompt.'], 422);
            AdminAudit::log('prompts', 'prompt_reset', $key, 'Reverted to the built-in prompt');
            json_out(['ok' => true, 'prompts' => AvPrompts::describe()]);
        }
        /* ---- Promotion recommendations (evidence for leadership, never a decision) ----
           POST, and in the $writing list: assessing a member reconciles their
           mentorship sessions, which finalises stale ones and can call Google. A
           GET that mutates state for a caller-chosen user_id is not a read. */
        case 'level_recommend': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $uid = (int) ($body['user_id'] ?? 0);
            if ($uid <= 0) json_out(['ok' => false, 'error' => 'A member id is required.'], 422);
            json_out(['ok' => true, 'recommendation' => Levels::recommend($uid)]);
        }

        // ---- Sign-in illustrations (admin-managed + schedulable) ----
        case 'art_list':
            json_out(['ok' => true, 'art' => av_auth_art_all(Database::pdo()), 'today' => array_map(fn($r) => (int) $r['id'], av_auth_art_active_today(Database::pdo()))]);
        case 'art_save':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            if (trim((string) ($body['image_url'] ?? '')) === '') json_out(['ok' => false, 'error' => 'Upload an image first.'], 422);
            if (($body['schedule_kind'] ?? '') === 'annual' && !(preg_match('/^\d{2}-\d{2}$/', (string) ($body['start_md'] ?? '')) && preg_match('/^\d{2}-\d{2}$/', (string) ($body['end_md'] ?? '')))) {
                json_out(['ok' => false, 'error' => 'A holiday window needs a start and end date (MM-DD).'], 422);
            }
            if (($body['schedule_kind'] ?? '') === 'range' && !(preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($body['start_date'] ?? '')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($body['end_date'] ?? '')))) {
                json_out(['ok' => false, 'error' => 'A date range needs a start and end date.'], 422);
            }
            json_out(['ok' => true, 'id' => av_auth_art_save(Database::pdo(), $body)]);
        case 'art_delete':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            av_auth_art_delete(Database::pdo(), (int) ($body['id'] ?? 0));
            json_out(['ok' => true]);

        // ---- Member management (RBAC console + audit) ----
        case 'mem_list':
            json_out(['ok' => true,
                'members' => $lms->membersForAdmin((string) ($_GET['q'] ?? ''), (string) ($_GET['role'] ?? ''), (string) ($_GET['status'] ?? '')),
                'counts'  => $lms->memberCounts(),
                'roles'   => array_keys(LmsAuth::ROLE_RANK),
                'audit'   => $lms->recentAudit(30)]);
        case 'mem_save':
            /* The older console's save, now the member desk's: one write path,
               so a status change here also ends sessions and the gate pass, and
               the same guards apply whichever screen the button is on. */
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $mid = (int) ($body['id'] ?? 0);
            if (!$lms->memberById($mid)) json_out(['ok' => false, 'error' => 'Member not found.'], 404);
            $r = MemberRoster::update($mid, array_intersect_key($body, array_flip(['role', 'status', 'level', 'birthday', 'reason'])), av_admin_actor(), $memberCtx());
            json_out($r['ok'] ? ['ok' => true, 'changed' => $r['changed'], 'member' => $lms->memberById($mid), 'level' => class_exists('Levels') ? Levels::of($mid) : null] : $r, $r['ok'] ? 200 : (in_array($r['code'] ?? '', ['own_account', 'staff_account', 'role_ceiling', 'admin_email', 'org_email'], true) ? 403 : 422));
        /* ── The member desk (lib/MemberRoster.php): validate → dry run → apply → audit ── */
        case 'roster_overview':
            json_out(['ok' => true] + MemberRoster::overview());
        case 'roster_list':
            json_out(['ok' => true, 'roles' => array_keys(LmsAuth::ROLE_RANK), 'levels' => class_exists('Levels') ? Levels::order() : ['O']]
                + MemberRoster::roster(array_intersect_key($_GET, array_flip(['q', 'role', 'status', 'centre', 'level', 'missing', 'kind', 'volunteer', 'membership', 'segment', 'work_role', 'sort', 'dir', 'page', 'page_size']))));
        /* ── The day-to-day desk, as NGG's admin has it (lib/MemberDesk.php) ── */
        case 'roster_centres':
            /* The office's list: open centres to put people in, every centre to filter by. */
            json_out(['ok' => true, 'centres' => array_column(Centres::all(), 'name'), 'open' => Centres::names()]);
        case 'roster_export':
            /* The filtered list, or the chosen members within it. It names people and
               their phones, so who took it, and how many, goes in the audit log. */
            $f = array_intersect_key($_GET, array_flip(['q', 'role', 'status', 'centre', 'level', 'missing', 'kind', 'volunteer', 'membership', 'segment', 'work_role', 'sort', 'dir']));
            $ids = array_values(array_filter(array_map('intval', explode(',', (string) ($_GET['ids'] ?? '')))));
            $x = MemberDesk::export($f, $ids);
            $lms->audit('member.export', '', $x['count'] . ' members' . ($ids ? ' (chosen)' : '') . ($x['capped'] ? ' — capped' : '') . ($f ? ' · ' . http_build_query($f) : ''), av_admin_actor());
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="afrovanguard-members-' . gmdate('Y-m-d') . '.csv"');
            header('Cache-Control: no-store');
            echo $x['csv'];
            exit;
        case 'member_notes':
            json_out(['ok' => true, 'notes' => MemberDesk::notes((int) ($_GET['id'] ?? 0)), 'activity' => MemberDesk::activity((int) ($_GET['id'] ?? 0)), 'me' => av_admin_actor()]);
        /* Following up on a member who needs attention (lib/MemberFollowUps.php). */
        case 'member_followup_open':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = MemberFollowUps::open((int) ($body['id'] ?? 0), (string) ($body['reason'] ?? ''), (string) ($body['owner'] ?? ''), (string) ($body['due_on'] ?? ''), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : ($r['code'] === 'already_open' ? 409 : 422));
        case 'member_followup_close':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = MemberFollowUps::close((int) ($body['followup_id'] ?? 0), (string) ($body['outcome'] ?? ''), (string) ($body['status'] ?? 'done'), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : ($r['code'] === 'not_found' ? 404 : 422));
        case 'member_activity':
            json_out(['ok' => true, 'activity' => MemberDesk::activity((int) ($_GET['id'] ?? 0))]);
        case 'member_note_add':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = MemberDesk::addNote((int) ($body['id'] ?? 0), (string) ($body['body'] ?? ''), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        case 'member_note_delete':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = MemberDesk::deleteNote((int) ($body['note_id'] ?? 0), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 403);
        case 'member_message':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = MemberDesk::message((array) ($body['ids'] ?? []), (string) ($body['title'] ?? ''), (string) ($body['body'] ?? ''), !empty($body['email']), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        /* ── Work roles, one list with descriptions (lib/MemberRoles.php) ── */
        case 'meetdiary_list':
            /* Filed by type, then year (lib/MeetingFolders.php, ADR 0139). */
            json_out(['ok' => true, 'folders' => MeetingFolders::folders(null), 'kinds' => MeetingFolders::KINDS,
                      'diaries' => MeetingFolders::find(null, ['kind' => (string) ($_GET['kind'] ?? ''), 'year' => (string) ($_GET['year'] ?? ''), 'q' => (string) ($_GET['q'] ?? ''), 'limit' => 200])]);
        case 'meetdiary_get':
            $mdOne = MeetingFolders::one(null, (int) ($_GET['id'] ?? 0));
            if (!$mdOne) json_out(['ok' => false, 'error' => 'No such meeting.'], 404);
            json_out(['ok' => true, 'meeting' => $mdOne]);
        /* ── Reference letters: the record first, then the letter (lib/ReferenceLetters.php, ADR 0036) ── */
        case 'ref_find':
            json_out(['ok' => true, 'members' => ReferenceLetters::find((string) ($_GET['q'] ?? ''))]);
        case 'ref_record':
            $refRec = ReferenceLetters::record((int) ($_GET['id'] ?? 0), Engage::hqToday());
            if (!$refRec) json_out(['ok' => false, 'error' => 'No such member.'], 404);
            json_out(['ok' => true, 'record' => $refRec, 'own' => (int) $refRec['user_id'] === (int) $memberCtx()['self_id']]);
        case 'ref_list':
            json_out(['ok' => true, 'letters' => ReferenceLetters::recent()]);
        case 'ref_get':
            $refRow = ReferenceLetters::get((int) ($_GET['id'] ?? 0));
            if (!$refRow) json_out(['ok' => false, 'error' => 'No such letter.'], 404);
            json_out(['ok' => true, 'letter' => $refRow]);
        case 'ref_issue':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $refUid = (int) ($body['id'] ?? 0);
            $r = ReferenceLetters::issue($refUid, (array) $body, av_admin_actor(), Engage::hqToday());
            if (($r['code'] ?? '') === 'needs_approval') {
                /* Below the standard: a second person decides, as for any sensitive act. A lone Super Admin acts alone. */
                $needs = Approvals::needsFor($role, av_admin_actor());
                if ($needs !== null) json_out(Approvals::hold('reference_letter', (array) $r['args'], (string) $r['summary'], av_admin_actor(), $role, (int) $memberCtx()['self_id'], $needs), 202);
                $r = ReferenceLetters::issue($refUid, (array) $body, av_admin_actor(), Engage::hqToday(), true);
            }
            json_out($r, $r['ok'] ? 200 : match ((string) ($r['code'] ?? '')) { 'own_record' => 403, 'not_found' => 404, 'record_not_checked' => 409, default => 422 });
        case 'ref_revoke':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = ReferenceLetters::revoke((int) ($body['letter_id'] ?? 0), (string) ($body['reason'] ?? ''), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : match ((string) ($r['code'] ?? '')) { 'own_record' => 403, 'not_found' => 404, 'revoked' => 409, default => 422 });
        case 'vdoc_list':
            json_out(['ok' => true, 'documents' => VerifyHub::registerList((string) ($_GET['q'] ?? '')), 'issuers' => VerifyHub::ISSUERS, 'kinds' => VerifyHub::KINDS, 'base' => VerifyHub::base()]);
        case 'vdoc_check':
            json_out(['ok' => true, 'check' => VerifyHub::check((string) ($_GET['code'] ?? ''), false)]);
        case 'vdoc_register':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = VerifyHub::register((array) $body, av_admin_actor());
            json_out($r, $r['ok'] ? 200 : (($r['code'] ?? '') === 'own_record' ? 403 : 422));
        case 'vdoc_withdraw':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $vdSerial = strtoupper(trim((string) ($body['serial'] ?? '')));
            $vdReason = (string) ($body['reason'] ?? '');
            $vd = VerifyHub::registered($vdSerial);
            if (!$vd) json_out(['ok' => false, 'error' => 'No such document.'], 404);
            if (VerifyHub::own((string) $vd['holder_email'], av_admin_actor()) && !AdminRoles::solo(av_admin_actor())) json_out(['ok' => false, 'code' => 'own_record', 'error' => 'Somebody else withdraws a document issued to you.'], 403);
            /* Withdrawing cannot be undone and a holder may already have shown it to an employer: a second person agrees. */
            if (mb_strlen(trim($vdReason)) >= 5 && $vd['status'] === 'valid') {
                $needs = Approvals::needsFor($role, av_admin_actor());
                if ($needs !== null) json_out(Approvals::hold('verify_withdraw', ['serial' => $vdSerial, 'reason' => $vdReason],
                    'Withdraw "' . $vd['title'] . '" for ' . $vd['holder'] . ' (' . $vdSerial . ')', av_admin_actor(), $role, (int) $memberCtx()['self_id'], $needs), 202);
            }
            $r = VerifyHub::withdraw($vdSerial, $vdReason, av_admin_actor());
            json_out($r, $r['ok'] ? 200 : match ((string) ($r['code'] ?? '')) { 'own_record' => 403, 'not_found' => 404, 'revoked' => 409, default => 422 });
        case 'partner_list': {
            $pnActor = av_admin_actor();
            $pn = Partnerships::staffList((string) ($_GET['status'] ?? 'open'));
            $pnOwners = [];
            foreach (QueueOwners::board('partners', $pnActor) as $pnB) $pnOwners[(int) $pnB['id']] = ['assignee' => $pnB['assignee'], 'due_by' => $pnB['due_by'], 'late' => $pnB['late'], 'mine' => $pnB['mine']];
            foreach ($pn['rows'] as &$pnRow) {
                $pnRow['own'] = Partnerships::own($pnRow, $pnActor);
                $pnRow['owner'] = $pnOwners[$pnRow['id']] ?? null;
            }
            unset($pnRow);
            json_out(['ok' => true, 'rows' => $pn['rows'], 'counts' => $pn['counts'], 'statuses' => Partnerships::STATUSES, 'team' => Partnerships::teamAddress()]);
        }
        case 'partner_take':
        case 'partner_status':
        case 'partner_note':
        case 'partner_reply': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            av_named_staff_required();
            $pnId = (int) ($body['id'] ?? 0); $pnActor = av_admin_actor();
            $r = match ($action) {
                'partner_take'   => Partnerships::take($pnId, (string) ($body['assignee'] ?? ''), (string) ($body['due_by'] ?? ''), $pnActor),
                'partner_status' => Partnerships::setStatus($pnId, (string) ($body['status'] ?? ''), (string) ($body['note'] ?? ''), $pnActor),
                'partner_note'   => Partnerships::note($pnId, (string) ($body['text'] ?? ''), $pnActor),
                default          => Partnerships::reply($pnId, (string) ($body['text'] ?? ''), $pnActor),
            };
            json_out($r, $r['ok'] ? 200 : match ((string) ($r['code'] ?? '')) { 'own_record' => 403, 'not_found' => 404, 'mail' => 502, default => 422 });
        }
        /* The people spine (ADR 0060): appointments, membership status, and the counts staff plan with. */
        case 'people_summary':
            json_out(['ok' => true, 'status' => MemberStatus::counts(), 'statuses' => MemberStatus::STATUSES,
                      'returned_quarter' => MemberStatus::returnedSince((new DateTimeImmutable(Engage::hqToday()))->modify('-90 days')->format('Y-m-d')),
                      'appointments' => Appointments::counts(), 'aspirations' => Aspirations::staffSummary(), 'categories' => Aspirations::CATEGORIES,
                      'details' => MemberDetails::summary()]);
        case 'appt_list':
            json_out(['ok' => true, 'rows' => Appointments::list([
                    'department' => (string) ($_GET['department'] ?? ''), 'project_id' => isset($_GET['project_id']) && $_GET['project_id'] !== '' ? (int) $_GET['project_id'] : -1,
                    'status' => (string) ($_GET['status'] ?? 'active'), 'q' => (string) ($_GET['q'] ?? ''), 'no_supervisor' => !empty($_GET['no_supervisor'])]),
                'departments' => Appointments::DEPARTMENTS, 'kinds' => Appointments::KINDS, 'authority' => Appointments::AUTHORITY, 'roles' => RoleDirectory::withHolders(), 'role_sections' => RoleDirectory::SECTIONS,
                'projects' => array_map(static fn($p) => ['id' => (int) $p['id'], 'name' => (string) $p['name']], VolunteerProjects::projects(false)),
                'counts' => Appointments::counts()]);
        case 'appt_create':
        case 'appt_change':
        case 'appt_end':
        case 'appt_sync':
        case 'member_alumni': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            av_named_staff_required();
            $apActor = av_admin_actor(); $apSelf = (int) $memberCtx()['self_id'];
            if ($action === 'appt_create' && Appointments::carriesAuthority(Appointments::kindOf($body))) {
                $needs = Approvals::needsFor($role, $apActor);
                if ($needs !== null) {
                    if ((int) ($body['user_id'] ?? 0) === $apSelf && !AdminRoles::solo(av_admin_actor())) json_out(['ok' => false, 'code' => 'own_record', 'error' => 'Somebody else appoints you.'], 403);
                    $apArgs = array_intersect_key($body, array_flip(['user_id', 'department', 'project_id', 'title', 'kind', 'reports_to', 'duties', 'starts_on', 'ends_on']));
                    json_out(Approvals::hold('appointment_create', $apArgs, 'Appoint member #' . (int) ($body['user_id'] ?? 0) . ' as ' . mb_substr((string) ($body['title'] ?? ''), 0, 120) . ' (' . (string) ($body['kind'] ?? '') . ')',
                        $apActor, $role, $apSelf, $needs), 202);
                }
            }
            $r = match ($action) {
                'appt_create'   => Appointments::appoint($body, $apActor, $apSelf),
                'appt_change'   => Appointments::change((int) ($body['id'] ?? 0), (array) ($body['patch'] ?? []), $apActor, $apSelf),
                'appt_end'      => Appointments::end((int) ($body['id'] ?? 0), (string) ($body['reason'] ?? ''), $apActor, $apSelf),
                'appt_sync'     => Appointments::syncPlacements(!empty($body['apply']), $apActor),
                default         => MemberStatus::setAlumni((int) ($body['user_id'] ?? 0), !empty($body['on']), (string) ($body['note'] ?? ''), $apActor, $apSelf),
            };
            json_out($r, $r['ok'] ? 200 : match ((string) ($r['code'] ?? '')) { 'own_record' => 403, 'not_found' => 404, 'duplicate', 'ended' => 409, default => 422 });
        }
        /* ── The institutional dashboard (lib/PeopleDashboard.php, ADR 0064): counts only ── */
        case 'people_dashboard':
            json_out(['ok' => true, 'd' => PeopleDashboard::institution(), 'departments' => Appointments::DEPARTMENTS, 'statuses' => MemberStatus::STATUSES, 'categories' => Aspirations::CATEGORIES]);
        /* ── Cycles of Influence (lib/Cycles.php, ADR 0063) ── */
        case 'cycle_list':
            json_out(['ok' => true, 'rows' => Cycles::all((string) ($_GET['status'] ?? '')), 'suggestions' => Cycles::suggestions(), 'summary' => Cycles::summary(),
                      'categories' => Aspirations::CATEGORIES, 'examples' => Cycles::EXAMPLES, 'activities' => Cycles::ACTIVITIES, 'statuses' => Cycles::STATUSES,
                      'attachable' => Cycles::attachable(),
                      'detail' => isset($_GET['id']) ? ['cycle' => Cycles::find((int) $_GET['id'], true), 'activities' => Cycles::activities((int) $_GET['id'])] : null]);
        case 'cycle_create':
        case 'cycle_update':
        case 'cycle_coordinator':
        case 'cycle_invite':
        case 'cycle_close':
        case 'cycle_circle_add':
        case 'cycle_circle_remove':
        case 'cycle_activity': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $cyActor = av_admin_actor(); $cySelf = (int) $memberCtx()['self_id']; $cyId = (int) ($body['id'] ?? 0);
            $r = match ($action) {
                'cycle_create'      => Cycles::create((array) $body, $cyActor, $cySelf),
                'cycle_update'      => Cycles::update($cyId, (array) ($body['patch'] ?? []), $cyActor),
                'cycle_coordinator' => Cycles::setCoordinator($cyId, (int) ($body['user_id'] ?? 0), $cyActor, $cySelf),
                'cycle_invite'      => Cycles::inviteByGoals($cyId, $cyActor),
                'cycle_close'       => Cycles::close($cyId, (string) ($body['outcome'] ?? ''), $cyActor),
                'cycle_circle_add'    => Cycles::attachCircle($cyId, (int) ($body['circle_id'] ?? 0), $cyActor, $cySelf),
                'cycle_circle_remove' => Cycles::detachCircle($cyId, (int) ($body['circle_id'] ?? 0), $cyActor, $cySelf),
                default             => Cycles::addActivity($cyId, (array) $body, 0, $cyActor),
            };
            json_out($r, $r['ok'] ? 200 : match ((string) ($r['code'] ?? '')) { 'own_record' => 403, 'not_found' => 404, 'closed', 'taken' => 409, default => 422 });
        }
        case 'reviews_list':
            $rv = Testimonials::staffList((string) ($_GET['status'] ?? 'pending'));
            $rvActor = av_admin_actor();
            foreach ($rv['rows'] as &$rvRow) $rvRow['own'] = Testimonials::own($rvRow, $rvActor);
            unset($rvRow);
            json_out(['ok' => true, 'rows' => $rv['rows'], 'counts' => $rv['counts'], 'statuses' => Testimonials::STATUSES, 'relations' => Testimonials::RELATIONS,
                      'auto' => Testimonials::autoPublish(), 'google' => GoogleReviews::configured()]);
        case 'review_decide':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $rvT = Testimonials::find((int) ($body['id'] ?? 0));
            if (!$rvT) json_out(['ok' => false, 'error' => 'No such testimony.'], 404);
            if (Testimonials::own($rvT, av_admin_actor()) && !AdminRoles::solo(av_admin_actor())) json_out(['ok' => false, 'code' => 'own_record', 'error' => 'Somebody else decides a testimony you wrote or one about you.'], 403);
            $r = Testimonials::decide((int) $rvT['id'], (string) ($body['action'] ?? ''), (string) ($body['note'] ?? ''), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : match ((string) ($r['code'] ?? '')) { 'own_record' => 403, 'not_found' => 404, default => 422 });
        case 'review_erase':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $rvT = Testimonials::find((int) ($body['id'] ?? 0));
            if (!$rvT) json_out(['ok' => false, 'error' => 'No such testimony.'], 404);
            if (Testimonials::own($rvT, av_admin_actor()) && !AdminRoles::solo(av_admin_actor())) json_out(['ok' => false, 'code' => 'own_record', 'error' => 'Somebody else erases a testimony you wrote or one about you.'], 403);
            $rvWhy = (string) ($body['reason'] ?? '');
            /* Erasing cannot be undone: a second person agrees. */
            if (mb_strlen(trim($rvWhy)) >= 5) {
                $needs = Approvals::needsFor($role, av_admin_actor());
                if ($needs !== null) json_out(Approvals::hold('testimony_erase', ['id' => (int) $rvT['id'], 'reason' => $rvWhy],
                    'Erase the testimony from ' . $rvT['author_name'] . ' (T' . (int) $rvT['id'] . ')', av_admin_actor(), $role, (int) $memberCtx()['self_id'], $needs), 202);
            }
            $r = Testimonials::erase((int) $rvT['id'], $rvWhy, av_admin_actor());
            json_out($r, $r['ok'] ? 200 : match ((string) ($r['code'] ?? '')) { 'own_record' => 403, 'not_found' => 404, default => 422 });
        case 'wall_pictures':
            json_out(['ok' => true, 'pictures' => Testimonials::pictures()]);
        case 'wall_picture_add':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            /* A file is uploaded first with action=upload (Storage, as every Studio picture); this keeps its address. */
            $r = Testimonials::addPicture((string) ($body['url'] ?? ''), (string) ($body['caption'] ?? ''), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        case 'wall_picture_remove':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Testimonials::removePicture((int) ($body['id'] ?? 0), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 404);
        case 'google_reviews_test':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $g = GoogleReviews::fetch(true);
            AdminAudit::log('testimonials', 'google_test', 'google', !empty($g['ok']) ? 'Fetched Google reviews: ' . (int) $g['count'] . ' reviews, rating ' . $g['rating'] : 'Google reviews fetch failed', null, av_admin_actor());
            json_out(!empty($g['ok']) ? ['ok' => true, 'rating' => $g['rating'], 'count' => $g['count'], 'shown' => count($g['reviews'])] : ['ok' => false, 'error' => $g['error'] ?? 'Google did not answer.'], !empty($g['ok']) ? 200 : 502);
        case 'gallery_list':
            json_out(['ok' => true, 'albums' => Gallery::staffList(Database::pdo()),
                      'initiatives' => array_values(array_map(static fn($i) => ['slug' => $i['slug'], 'name' => $i['name']], PublicProjects::initiatives()))]);
        case 'gallery_album_save':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Gallery::saveAlbum(Database::pdo(), $body, av_admin_actor());
            json_out($r, $r['ok'] ? 200 : (($r['code'] ?? '') === 'not_found' ? 404 : 422));
        case 'gallery_album_hide':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Gallery::hideAlbum(Database::pdo(), (int) ($body['id'] ?? 0), !empty($body['hide']), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 404);
        case 'gallery_photo_add':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            /* A file is uploaded first with action=upload, as every Studio picture; this keeps its address. */
            $r = Gallery::addPhoto(Database::pdo(), (int) ($body['album_id'] ?? 0), (string) ($body['url'] ?? ''), (string) ($body['caption'] ?? ''), (string) ($body['alt'] ?? ''), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : (($r['code'] ?? '') === 'not_found' ? 404 : 422));
        case 'gallery_photo_remove':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Gallery::removePhoto(Database::pdo(), (int) ($body['id'] ?? 0), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 404);
        case 'project_records':
            $prPdo = Database::pdo(); $prActor = av_admin_actor();
            $prRows = PublicProjects::queue($prPdo, (string) ($_GET['state'] ?? 'asked'));
            foreach ($prRows as &$prRow) $prRow['own'] = PublicProjects::ownBlocks($prPdo, (int) $prRow['id'], $prActor);
            unset($prRow);
            json_out(['ok' => true, 'rows' => $prRows, 'states' => PublicProjects::STATES, 'tabs' => PublicProjects::TABS, 'counts' => PublicProjects::tabCounts($prPdo)]);
        case 'project_record_decide':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $prPdo = Database::pdo(); $prId = (int) ($body['id'] ?? 0);
            /* Nobody decides a project they are part of. */
            if (PublicProjects::ownBlocks($prPdo, $prId, av_admin_actor())) json_out(['ok' => false, 'code' => 'own_record', 'error' => 'You are part of this project, so another member of staff must decide it.'], 403);
            $r = PublicProjects::decide($prPdo, $prId, (string) ($body['verb'] ?? ''), (string) ($body['note'] ?? ''), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : match ((string) ($r['code'] ?? '')) { 'own_record' => 403, 'not_found' => 404, default => 422 });
        /* Announcing a project's dates on the public calendar before it has a public record (lib/ProjectCalendar, ADR 0074). */
        case 'project_calendar':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $pcPdo = Database::pdo(); $pcId = (int) ($body['id'] ?? 0);
            if (PublicProjects::ownBlocks($pcPdo, $pcId, av_admin_actor())) json_out(['ok' => false, 'code' => 'own_record', 'error' => 'You are part of this project, so another member of staff must decide it.'], 403);
            $r = ProjectCalendar::show($pcPdo, $pcId, !empty($body['show']), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : match ((string) ($r['code'] ?? '')) { 'own_record' => 403, 'not_found' => 404, default => 422 });
        /* A project's cover photo (lib/ProjectCalendar::setCover, ADR 0076): uploaded with 'upload' first, then set here. */
        case 'project_cover':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $pvPdo = Database::pdo(); $pvId = (int) ($body['id'] ?? 0);
            if (PublicProjects::ownBlocks($pvPdo, $pvId, av_admin_actor())) json_out(['ok' => false, 'code' => 'own_record', 'error' => 'You are part of this project, so another member of staff must decide it.'], 403);
            $r = ProjectCalendar::setCover($pvPdo, $pvId, (string) ($body['url'] ?? ''), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : match ((string) ($r['code'] ?? '')) { 'own_record' => 403, 'not_found' => 404, default => 422 });
        /* The hero of each expression's page (lib/ExpressionHero, ADR 0084): the photo is uploaded with 'upload' first, then set here. */
        case 'expression_heroes':
            json_out(['ok' => true, 'rows' => ExpressionHero::overview(Database::pdo()), 'min_width' => ExpressionHero::MIN_WIDTH,
                      'headline_max' => ExpressionHero::HEADLINE_MAX, 'intro_max' => ExpressionHero::INTRO_MAX]);
        case 'expression_hero_save':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = ExpressionHero::set(Database::pdo(), (string) ($body['slug'] ?? ''), is_array($body['hero'] ?? null) ? $body['hero'] : [], av_admin_actor());
            json_out($r, $r['ok'] ? 200 : (($r['code'] ?? '') === 'not_found' ? 404 : 422));
        /* Adding a project from the Studio (lib/WorkProjects::createFor): staff name its lead. */
        case 'project_add_options':
            $paParents = [];
            foreach (WorkProjects::parents() as $paId => $paName) $paParents[] = ['id' => $paId, 'name' => $paName];
            json_out(['ok' => true, 'parents' => $paParents, 'event_kinds' => ProjectActivity::EVENT_KINDS, 'partner_kinds' => ProjectActivity::PARTNER_KINDS,
                      'team_max' => WorkProjects::TEAM_MAX, 'events_max' => WorkProjects::EVENTS_AT_ADD, 'evidence_max' => WorkProjects::EVIDENCE_AT_ADD,
                      'types' => WorkProjects::TYPES, 'type_help' => WorkProjects::TYPE_HELP, 'summary_min' => PublicProjects::SUMMARY_MIN]);
        case 'project_find_lead':
            json_out(['ok' => true, 'people' => WorkProjects::findLeads(Database::pdo(), (string) ($_GET['q'] ?? ''))]);
        case 'project_add':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            /* Any Studio admin adds projects, the admin-token sign-in included; the audit trail names who. */
            WorkProjects::$actor = av_admin_actor();
            /* With files it comes as multipart: the form in a 'payload' field, each file as evidence_file_N. */
            if (isset($_POST['payload'])) $body = json_decode((string) $_POST['payload'], true) ?: [];
            $paEvidence = [];
            foreach (array_values(is_array($body['evidence'] ?? null) ? $body['evidence'] : []) as $paN => $paEv) {
                if (!is_array($paEv)) { $paEvidence[] = $paEv; continue; }
                $paF = $_FILES['evidence_file_' . $paN] ?? null;
                $paEvidence[] = ['kind' => (string) ($paEv['kind'] ?? ''), 'caption' => (string) ($paEv['caption'] ?? ''), 'url' => (string) ($paEv['url'] ?? ''),
                                 'file' => is_array($paF) && is_uploaded_file((string) ($paF['tmp_name'] ?? '')) ? $paF : null];
            }
            $r = WorkProjects::createFor(Database::pdo(), (int) $memberCtx()['self_id'], (int) ($body['lead_id'] ?? 0), [
                'title' => (string) ($body['title'] ?? ''), 'summary' => (string) ($body['summary'] ?? ''), 'parent_id' => (int) ($body['parent_id'] ?? 0),
                'starts_on' => (string) ($body['starts_on'] ?? ''), 'ends_on' => (string) ($body['ends_on'] ?? ''), 'location' => (string) ($body['location'] ?? ''),
                'status' => (string) ($body['status'] ?? 'active'), 'kind' => (string) ($body['kind'] ?? ''), 'evidence' => $paEvidence,
                'team' => is_array($body['team'] ?? null) ? $body['team'] : [],
                'partners' => is_array($body['partners'] ?? null) ? $body['partners'] : [],
                'events' => is_array($body['events'] ?? null) ? $body['events'] : [],
            ]);
            /* "Publish it now": the same decision as the records list, by the same person, with the
               same checks (readiness, never a project they are on). If it is not ready the project
               is still added and the reason comes back, so nothing typed is lost. */
            if ($r['ok'] && !empty($body['publish'])) {
                $paPub = PublicProjects::decide(Database::pdo(), (int) $r['id'], 'publish', '', av_admin_actor());
                $r['published'] = !empty($paPub['ok']);
                if (!$r['published']) $r['publish_error'] = (string) ($paPub['error'] ?? 'It could not be published.');
            }
            json_out($r, $r['ok'] ? 200 : match ((string) ($r['code'] ?? '')) { 'auth' => 401, 'own_record' => 403, 'upload' => 502, default => 422 });
        /* Review and correct a project from the Studio (lib/ProjectReview, ADR 0055). A named person,
           never a project they are on, every change in the audit trail (WorkProjects::audit). */
        case 'project_view':
            json_out(ProjectReview::view(Database::pdo(), (int) ($_GET['id'] ?? 0), (int) $memberCtx()['self_id']) + ['parents' => array_map(static fn($k, $v) => ['id' => $k, 'name' => $v], array_keys(WorkProjects::parents()), WorkProjects::parents()),
                'types' => WorkProjects::TYPES, 'event_kinds' => ProjectActivity::EVENT_KINDS, 'summary_min' => PublicProjects::SUMMARY_MIN]);
        case 'project_staff_save':
        case 'project_staff_event_save':
        case 'project_staff_event_remove':
        case 'project_staff_evidence':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            WorkProjects::$actor = av_admin_actor();
            $psPdo = Database::pdo(); $psId = (int) ($body['id'] ?? 0); $psMe = (int) $memberCtx()['self_id'];
            $r = match ($action) {
                'project_staff_save' => ProjectReview::update($psPdo, $psId, $psMe, is_array($body['project'] ?? null) ? $body['project'] : []),
                'project_staff_event_save' => ProjectReview::saveEvent($psPdo, $psId, $psMe, is_array($body['event'] ?? null) ? $body['event'] : []),
                'project_staff_evidence' => ProjectReview::showEvidence($psPdo, $psId, (int) ($body['evidence_id'] ?? 0), $psMe, ($body['show'] ?? false) === true, ($body['consent'] ?? false) === true, ($body['guardian'] ?? false) === true),
                default => ProjectReview::removeEvent($psPdo, $psId, (int) ($body['event_id'] ?? 0), $psMe),
            };
            json_out($r, $r['ok'] ? 200 : match ((string) ($r['code'] ?? '')) { 'auth' => 401, 'own_record' => 403, 'not_found' => 404, default => 422 });
        /* A partner's logo, shown on every record it partners (lib/PartnerLogos, ADR 0082). */
        case 'partner_logo_set':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = PartnerLogos::set(Database::pdo(), (string) ($body['name'] ?? ''), (string) ($body['url'] ?? ''), (int) $memberCtx()['self_id'], av_admin_actor());
            json_out($r, $r['ok'] ? 200 : match ((string) ($r['code'] ?? '')) { 'own_record' => 403, 'not_found' => 404, default => 422 });
        case 'meetdiary_quarter':
            $mdQ = (string) ($_GET['quarter'] ?? '');
            if (!MeetingDiary::quarterRange($mdQ)) json_out(['ok' => false, 'error' => 'Give a quarter like 2026-Q4.'], 422);
            $mdRows = MeetingDiary::quarter($mdQ);
            $mdNames = []; $mdCerts = [];
            if ($mdRows) {
                $mdIds = implode(',', array_map('intval', array_keys($mdRows)));
                foreach (Database::pdo()->query("SELECT id, name FROM lms_users WHERE id IN ($mdIds)")->fetchAll(PDO::FETCH_ASSOC) as $r) $mdNames[(int) $r['id']] = (string) $r['name'];
                $st = Database::pdo()->prepare("SELECT user_id, serial FROM commitment_certificates WHERE quarter = ? AND status = 'valid'");
                $st->execute([$mdQ]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $mdCerts[(int) $r['user_id']] = (string) $r['serial'];
            }
            $mdOut = [];
            foreach ($mdRows as $uid => $b) $mdOut[] = ['id' => $uid, 'name' => $mdNames[$uid] ?? ('Member #' . $uid), 'certificate' => $mdCerts[$uid] ?? ''] + $b;
            usort($mdOut, fn($a, $b) => strcasecmp($a['name'], $b['name']));
            json_out(['ok' => true, 'quarter' => $mdQ, 'members' => $mdOut]);
        case 'psess_list':
        case 'psess_refresh':
            /* CACENTRE keeps the calendar; this is what it last sent. */
            $psCal = ProgrammeSessions::calendar($action === 'psess_refresh');
            $psYear = max(2000, min(2100, (int) ($_GET['year'] ?? date('Y'))));
            json_out(['ok' => true, 'year' => $psYear, 'sessions' => ProgrammeSessions::forYear($psYear), 'now' => ProgrammeSessions::now(),
                'source' => ['fetched_at' => $psCal['fetched_at'] ? gmdate('c', $psCal['fetched_at']) : '', 'stale' => $psCal['stale'], 'error' => $psCal['error'], 'edit_url' => ProgrammeSessions::consoleUrl()]]);
        /* ── Events: ours (lib/SiteEvents.php) and Africa GATES's (lib/AvEvents.php) ── */
        case 'sev_list':
        case 'sev_refresh':
            $sevAll = SiteEvents::all();
            /* Each row says how it repeats, as the form's "Repeats" list names it (ADR 0083). */
            foreach (['upcoming', 'past'] as $sevK) foreach ($sevAll[$sevK] as $sevI => $sevR) {
                $sevRule = SiteEvents::rule($sevR);
                $sevAll[$sevK][$sevI]['repeat'] = SiteEvents::presetOf($sevR);
                $sevAll[$sevK][$sevI]['repeat_until'] = (string) ($sevRule['until'] ?? '');
            }
            json_out(['ok' => true, 'upcoming' => $sevAll['upcoming'], 'past' => array_slice($sevAll['past'], 0, 30),
                'gates' => AvEvents::status($action === 'sev_refresh'), 'gates_events' => AvEvents::latest(12),
                'audiences' => SiteEvents::AUDIENCES, 'statuses' => SiteEvents::STATUSES, 'categories' => SiteEvents::CATEGORIES, 'repeats' => SiteEvents::REPEATS,
                'google' => class_exists('GoogleWorkspace') && GoogleWorkspace::calendarWriteEnabled()]);
        case 'sev_save':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = SiteEvents::save((array) $body, av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        case 'sev_delete':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = SiteEvents::delete((int) ($body['id'] ?? 0), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 404);
        case 'psess_report':
            $r = ProgrammeSessions::report((string) ($_GET['sid'] ?? ''));
            json_out($r ? ['ok' => true] + $r : ['ok' => false, 'error' => 'CACENTRE no longer lists that session.'], $r ? 200 : 404);
        case 'roles_list':
            json_out(['ok' => true, 'roles' => MemberRoles::all()]);
        case 'role_save':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = MemberRoles::save((int) ($body['id'] ?? 0), (string) ($body['name'] ?? ''), (string) ($body['description'] ?? ''), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        case 'role_delete':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = MemberRoles::delete((int) ($body['id'] ?? 0), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 404);
        /* ── Verification: being a member is an act with a record, not an
              email domain (lib/MemberVerification.php) ── */
        case 'member_verify_list':
            json_out(['ok' => true, 'waiting' => MemberVerification::toVerify(max(1, min(500, (int) ($_GET['limit'] ?? 200)))),
                      'domain' => defined('AV_ORG_DOMAIN') ? AV_ORG_DOMAIN : 'afrovanguard.org.ng']);
        case 'member_verify':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $mid = (int) ($body['id'] ?? 0);
            if (!$lms->memberById($mid)) json_out(['ok' => false, 'error' => 'No such account.'], 404);
            $r = MemberVerification::verify($mid, (string) ($body['basis'] ?? ''), av_admin_actor(), (string) ($body['note'] ?? ''));
            json_out($r, $r['ok'] ? 200 : 422);
        case 'member_unverify':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = MemberVerification::unverify((int) ($body['id'] ?? 0), (string) ($body['reason'] ?? ''), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        case 'member_decline':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = MemberVerification::decline((int) ($body['id'] ?? 0), (string) ($body['reason'] ?? ''), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        /* ── Approvals: an admin's sensitive acts, kept for a second person (lib/Approvals.php) ── */
        case 'approvals_list':
            json_out(Approvals::list((string) ($_GET['status'] ?? 'pending'), av_admin_actor()));
        case 'approval_decide':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Approvals::decide((int) ($body['id'] ?? 0), (string) ($body['decision'] ?? ''), (string) ($body['reason'] ?? ''), av_admin_actor(), $runMemberOp);
            json_out($r, $r['ok'] ? 200 : (($r['code'] ?? '') === 'own_request' ? 403 : 409));
        case 'approval_withdraw':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Approvals::withdraw((int) ($body['id'] ?? 0), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 404);
        /* ── What members ask for from their own portal (lib/MemberRequests.php) ── */
        case 'member_requests_list':
            json_out(MemberRequests::queue((string) ($_GET['status'] ?? 'pending')));
        case 'member_request_decide':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = MemberRequests::decide((int) ($body['id'] ?? 0), (string) ($body['decision'] ?? ''), (string) ($body['reason'] ?? ''), av_admin_actor(), $memberCtx());
            json_out($r, $r['ok'] ? 200 : 409);
        /* ── What members picked when joining: a role, a project, ideas (lib/MemberPicks.php, ADR 0086) ── */
        case 'member_picks':
            json_out(['ok' => true] + MemberPicks::queue() + ['posts' => MemberExchange::queue()]);
        case 'member_pick_decide':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            av_named_staff_required();
            /* A member's need or offer (lib/MemberExchange.php, ADR 0127): checked here before members see it. */
            if (($body['kind'] ?? '') === 'post') {
                $r = MemberExchange::decide((int) ($body['id'] ?? 0), !empty($body['yes']), (string) ($body['reason'] ?? ''), av_admin_actor(), (int) ($memberCtx()['self_id'] ?? 0));
                json_out($r, $r['ok'] ? 200 : (($r['code'] ?? '') === 'own_record' ? 403 : 409));
            }
            $r = MemberPicks::decide((string) ($body['kind'] ?? ''), (int) ($body['id'] ?? 0), !empty($body['yes']), (string) ($body['reason'] ?? ''),
                av_admin_actor(), (int) ($memberCtx()['self_id'] ?? 0), (string) ($body['type'] ?? 'general'));
            json_out($r, $r['ok'] ? 200 : (($r['code'] ?? '') === 'own_record' ? 403 : 409));
        /* ── Centres, one list with codes (lib/Centres.php) ── */
        case 'centres_list':
            json_out(['ok' => true, 'centres' => Centres::all(), 'cacentre' => Centres::cacentreState()]);
        case 'centre_save':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Centres::save(['id' => $body['id'] ?? 0, 'name' => $body['name'] ?? '', 'code' => $body['code'] ?? ''], av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        case 'centre_status':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Centres::setStatus((int) ($body['id'] ?? 0), (string) ($body['status'] ?? ''), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        case 'centre_delete':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Centres::delete((int) ($body['id'] ?? 0), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 409);
        case 'roster_get':
            $m = MemberRoster::get((int) ($_GET['id'] ?? 0));
            if ($m) {
                $m['verified'] = ['state' => MemberVerification::state((int) $m['id']),
                                  'history' => MemberVerification::historyFor((int) $m['id'])];

                /* How they are doing, beside who they are (lib/MemberEvaluation.php). */
                $m['followup_team'] = MemberFollowUps::team(); $m['followup_me'] = av_admin_actor();
                try { $m['evaluation'] = MemberEvaluation::evaluate((int) $m['id']); }
                catch (Throwable $e) { error_log('[roster_get] evaluation: ' . $e->getMessage()); $m['evaluation'] = ['ok' => false]; }
                /* Their Academy, in brief, with a link to the full learner record (lib/AcademyPeople.php). */
                try { $m['academy'] = AcademyPeople::summary((int) $m['id']); } catch (Throwable $e) { $m['academy'] = null; }
            }
            json_out($m ? ['ok' => true, 'member' => $m] : ['ok' => false, 'error' => 'No such member.'], $m ? 200 : 404);
        case 'ngv_intake':
            json_out(['ok' => true, 'waiting' => NgvIntake::waiting()]);
        case 'ngv_intake_email':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = NgvIntake::supplyEmail((string) ($body['ngg_member_id'] ?? ''), (string) ($body['email'] ?? ''));
            json_out($r, $r['ok'] ? 200 : 422);
        case 'ngv_intake_consent':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = NgvIntake::recordConsent((string) ($body['ngg_member_id'] ?? ''), (string) ($body['method'] ?? ''), (string) ($body['guardian'] ?? ''), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        case 'roster_duplicates':
            json_out(['ok' => true, 'groups' => MemberRoster::duplicates()]);
        case 'roster_create':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = MemberRoster::create($body, av_admin_actor(), 'studio', $memberCtx());
            json_out($r, $r['ok'] ? 200 : (isset($r['code']) ? 403 : 422));
        case 'roster_update':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            /* The reason travels with a suspension or its lifting, so the committee's case says why (audit, 2026-12-23). */
            $patch = array_intersect_key($body, array_flip(['name', 'email', 'phone', 'centre', 'role', 'status', 'level', 'birthday', 'joined_on', 'notes', 'work_roles', 'about', 'reason']));
            $r = $runMemberOp('roster_update', ['id' => $body['id'] ?? 0] + $patch, av_admin_actor(), $memberCtx());
            json_out($r, $r['ok'] ? 200 : (in_array($r['code'] ?? '', ['own_account', 'staff_account', 'role_ceiling', 'admin_email', 'org_email'], true) ? 403 : 422));
        /* ── Dues membership (lib/Membership.php) ── */
        case 'roster_membership':
            $mid = (int) ($_GET['id'] ?? 0);
            if (!$lms->memberById($mid)) json_out(['ok' => false, 'error' => 'No such member.'], 404);
            json_out(['ok' => true, 'membership' => Membership::summary($mid), 'methods' => Membership::METHODS] + Membership::history($mid));
        case 'roster_membership_change':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $mid = (int) ($body['id'] ?? 0);
            if (!$lms->memberById($mid)) json_out(['ok' => false, 'error' => 'No such member.'], 404);
            if ($mid === $memberCtx()['self_id'] && !AdminRoles::solo(av_admin_actor())) json_out(['ok' => false, 'code' => 'own_account', 'error' => 'Your own membership is changed by another admin.'], 403);
            $do = (string) ($body['do'] ?? '');
            $note = (string) ($body['note'] ?? '');
            /* Months with no money and a membership that never expires are a
               gift of dues: they wait for a second person (Batch L2), a Super
               Admin's for another Super Admin while one exists. */
            if ($do === 'lifetime' || ($do === 'grant' && (int) ($body['amount_ngn'] ?? 0) === 0)) {
                $needs = Approvals::needsFor($role, av_admin_actor());
                if ($needs !== null) {
                    $args = ['user_id' => $mid, 'do' => $do, 'months' => (int) ($body['months'] ?? 12), 'method' => (string) ($body['method'] ?? ''), 'note' => $note];
                    $chk = Membership::heldGrantSummary($args);
                    if (empty($chk['ok'])) json_out($chk, 422);
                    json_out(Approvals::hold('dues_grant', $args, (string) $chk['summary'], av_admin_actor(), $role, (int) $memberCtx()['self_id'], $needs), 202);
                }
            }
            /* Ending one member's dues waits for a second person, as ending several does (roster_bulk). */
            if ($do === 'cancel' && ($held = Approvals::intercept('roster_bulk', ['ids' => [$mid], 'action' => 'membership_cancel', 'value' => ['note' => $note]], $memberCtx(), av_admin_actor()))) json_out($held, 202);
            $r = match ($do) {
                'grant'     => Membership::grant($mid, ['months' => (int) ($body['months'] ?? 12), 'amount_ngn' => (int) ($body['amount_ngn'] ?? 0),
                                   'method' => (string) ($body['method'] ?? ''), 'reference' => (string) ($body['reference'] ?? ''), 'note' => $note, 'actor' => av_admin_actor()]),
                'lifetime'  => Membership::lifetime($mid, $note, av_admin_actor()),
                'cancel'    => Membership::cancel($mid, $note, av_admin_actor()),
                'reinstate' => Membership::reinstate($mid, av_admin_actor()),
                default     => ['ok' => false, 'error' => 'Unknown membership change.'],
            };
            json_out($r, $r['ok'] ? 200 : 422);
        /* ── Dues: the rules, and who is behind (lib/Membership.php) ── */
        case 'dues_settings':
            json_out(['ok' => true, 'settings' => Membership::settings(), 'levels' => class_exists('Levels') ? Levels::order() : ['O'],
                      'owing_levels' => Membership::owingLevels(), 'plan' => defined('AV_DUES_PLAN_CODE') && AV_DUES_PLAN_CODE,
                      'can_edit' => $role === 'superadmin', 'obliged' => Membership::countWhere(Membership::obligedSql())] + ['owing' => Membership::owingSummary()]);
        /* The Academy membership price (lib/AcademyPricing). Anyone in the
           Studio may see it; admins and above set it ($managementOnly). */
        case 'ac_pricing':
            json_out(['ok' => true, 'settings' => AcademyPricing::settings(), 'shipped_ngn' => AcademyPricing::shipped(),
                'mode' => AcademyDonation::settings()['mode'], 'min_usd' => AcademyDonation::minUsd(),
                'can_edit' => !in_array($role, ['editor'], true)]);
        case 'ac_pricing_save':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = AcademyPricing::save(['membership_ngn' => $body['membership_ngn'] ?? ''], av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        case 'ac_pricing_reset':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            json_out(AcademyPricing::reset(av_admin_actor()));
        case 'dues_settings_save':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = Membership::saveSettings(array_intersect_key($body, array_flip(['enabled', 'monthly_ngn', 'annual_ngn', 'start', 'from_level'])), av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        /* ── Academy membership: donation or fixed price (lib/AcademyDonation.php) ── */
        case 'academy_membership':
            json_out(['ok' => true, 'settings' => AcademyDonation::settings() + ['fixed_ngn' => AcademyDonation::fixedNgn()], 'can_edit' => $role === 'superadmin',
                      'preview' => ['headline' => AcademyDonation::headline(), 'note' => AcademyDonation::note(), 'button' => AcademyDonation::buttonLabel(), 'from_ngn' => AcademyDonation::fromNgn()]]);
        case 'academy_membership_save':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            /* The fixed price has one home, AcademyPricing (its history, and payments in flight held
               to the price they started at); this card edits that same figure. */
            if (isset($body['fixed_ngn']) && trim((string) $body['fixed_ngn']) !== '' && (int) preg_replace('/\D/', '', (string) $body['fixed_ngn']) !== AcademyPricing::membershipNgn()) {
                $p = AcademyPricing::save(['membership_ngn' => $body['fixed_ngn']], av_admin_actor());
                if (!$p['ok']) json_out(['ok' => false, 'error' => $p['error'] ?? 'The fixed price was not saved.', 'fields' => ['fixed_ngn' => $p['error'] ?? '']], 422);
            }
            $r = AcademyDonation::save(array_intersect_key($body, array_flip(['mode', 'min_usd', 'usd_ngn', 'headline', 'note'])), av_admin_actor());
            if ($r['ok']) $r['settings'] = ($r['settings'] ?? AcademyDonation::settings()) + ['fixed_ngn' => AcademyDonation::fixedNgn()];
            json_out($r, $r['ok'] ? 200 : 422);
        case 'dues_owing':
            /* The largest debts first, with names: the list the office calls from. */
            $o = Membership::owingSummary(max(1, min(500, (int) ($_GET['limit'] ?? 100))));
            $who = [];
            if (!empty($o['top'])) {
                $ids = array_map('intval', array_keys($o['top']));
                $st = Database::pdo()->query('SELECT u.id, u.name, u.email, u.level, p.phone, p.centre FROM lms_users u LEFT JOIN member_profiles p ON p.user_id = u.id WHERE u.id IN (' . implode(',', $ids) . ')');
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $who[(int) $r['id']] = $r;
            }
            $list = [];
            foreach ($o['top'] ?? [] as $id => $a) $list[] = ($who[$id] ?? ['id' => $id]) + $a;
            unset($o['top']);
            json_out(['ok' => true, 'summary' => $o, 'members' => $list]);
        /* ── Offline payments (lib/OfflinePayments.php): credited only once the receipt is checked ── */
        case 'offline_list':
            /* `me` so the desk can grey out "approve against the check" on the
               viewer's own payment, which OfflinePayments::override refuses. */
            json_out(['ok' => true, 'payments' => OfflinePayments::queue((string) ($_GET['status'] ?? '')), 'counts' => OfflinePayments::counts(),
                      'reader' => class_exists('Gemini') && Gemini::configured(), 'can_override' => $role === 'superadmin', 'me' => av_admin_actor()]);
        case 'offline_get':
            $op = OfflinePayments::get((int) ($_GET['id'] ?? 0));
            json_out($op ? ['ok' => true, 'payment' => $op] : ['ok' => false, 'error' => 'No such payment.'], $op ? 200 : 404);
        case 'offline_evidence':
            /* The receipt itself, for the person deciding. Private: served only
               here, to management, never from a public path. */
            $ev = OfflinePayments::evidence((int) ($_GET['id'] ?? 0));
            if (!$ev) json_out(['ok' => false, 'error' => 'No evidence on file.'], 404);
            header_remove('Content-Type');
            header('Content-Type: ' . $ev[1]);
            header('Content-Disposition: inline; filename="receipt"');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, no-store');
            header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
            echo $ev[0]; exit;
        case 'offline_submit':
            /* The office records a payment for somebody — with the receipt, checked like a member's own. */
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $mid = (int) ($body['id'] ?? 0);
            if ($mid === $memberCtx()['self_id'] && !AdminRoles::solo(av_admin_actor())) json_out(['ok' => false, 'code' => 'own_account', 'error' => 'Your own payment is recorded by another admin, or by you from the portal.'], 403);
            $f = $_FILES['evidence'] ?? null;
            $okf = $f && (int) ($f['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file((string) $f['tmp_name']);
            $r = OfflinePayments::submit($mid, ['purpose' => (string) ($body['purpose'] ?? 'dues'), 'months' => (int) ($body['months'] ?? 12),
                'amount_ngn' => $body['amount_ngn'] ?? 0, 'method' => (string) ($body['method'] ?? ''), 'reference' => (string) ($body['reference'] ?? ''),
                'paid_on' => (string) ($body['paid_on'] ?? '')], $okf ? (string) file_get_contents((string) $f['tmp_name']) : '', $okf ? Storage::mime((string) $f['tmp_name']) : '', av_admin_actor(), 'staff');
            json_out($r, $r['ok'] ? 200 : 422);
        case 'offline_exceptions':
            json_out(['ok' => true, 'exceptions' => OfflinePayments::exceptions((int) ($_GET['user_id'] ?? 0)), 'days' => OfflinePayments::EXCEPTION_DAYS]);
        case 'offline_exception_grant': {
            /* Paystack first; offline is opened per member by a Super Admin, with a reason they read. */
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $uid = (int) ($body['user_id'] ?? 0);
            if ($uid <= 0 && ($em = mb_strtolower(trim((string) ($body['email'] ?? '')))) !== '') {
                $st = Database::pdo()->prepare('SELECT id FROM lms_users WHERE LOWER(email) = ?'); $st->execute([$em]); $uid = (int) $st->fetchColumn();
            }
            if ($uid > 0 && $uid === $memberCtx()['self_id'] && !AdminRoles::solo(av_admin_actor())) json_out(['ok' => false, 'code' => 'own_account', 'error' => 'This is your own account. Another Super Admin opens it.'], 403);
            $r = OfflinePayments::grantException($uid, (string) ($body['purpose'] ?? ''), (string) ($body['reason'] ?? ''), av_admin_actor(), $role);
            json_out($r, $r['ok'] ? 200 : (($r['code'] ?? '') === 'superadmin_only' ? 403 : 422));
        }
        case 'offline_exception_revoke':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = OfflinePayments::revokeException((int) ($body['id'] ?? 0), (string) ($body['reason'] ?? ''), av_admin_actor(), $role);
            json_out($r, $r['ok'] ? 200 : (($r['code'] ?? '') === 'superadmin_only' ? 403 : 422));
        case 'holiday_report': {
            $r = HolidayGift::report();
            /* The screen needs the totals and the claims; the members who have not claimed are only counted here (the CSV lists them). */
            $r['claims'] = array_values(array_map(static fn($x) => ['name' => $x['name'], 'centre' => $x['centre']] + $x['claim'], array_filter($r['rows'], static fn($x) => $x['claim'] !== null)));
            unset($r['rows']);
            json_out(['ok' => true, 'me' => strtolower(av_admin_actor())] + $r);
        }
        case 'engagement_board': {
            $f = array_intersect_key($_GET, array_flip(['centre', 'level', 'standing', 'step', 'q', 'sort']));
            json_out(['ok' => true, 'standings' => EngagementBoard::STANDINGS, 'levels' => array_map(static fn($l) => ['code' => $l, 'label' => Levels::labelOf($l)], Levels::order())] + EngagementBoard::board($f));
        }
        case 'engagement_export': {
            $f = array_intersect_key($_GET, array_flip(['centre', 'level', 'standing', 'step', 'q', 'sort']));
            $csv = EngagementBoard::csv($f);
            /* Names and activity leave the building: who took them is kept. */
            AdminAudit::log('people', 'engagement.export', '', 'Exported the engagement board (' . (substr_count($csv, "\n") - 1) . ' members) to CSV');
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="engagement-' . date('Y-m-d') . '.csv"');
            header('Cache-Control: no-store, private');
            echo "\xEF\xBB\xBF" . $csv;
            exit;
        }
        case 'holiday_export': {
            $csv = HolidayGift::csv();
            /* Addresses and phones leave the building: who took them is kept. */
            AdminAudit::log('engage', 'holiday_gift.export', HolidayGift::SEASON, 'Exported the holiday gift list (' . (substr_count($csv, "\n") - 1) . ' members) to CSV');
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="holiday-gifts-' . date('Y-m-d') . '.csv"');
            header('Cache-Control: no-store, private');
            echo "\xEF\xBB\xBF" . $csv;
            exit;
        }
        case 'holiday_move': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = HolidayGift::move((int) ($body['id'] ?? 0), (string) ($body['to'] ?? ''), av_admin_actor(), (string) ($body['note'] ?? ''));
            json_out($r, $r['ok'] ? 200 : (($r['code'] ?? '') === 'own' ? 403 : (($r['code'] ?? '') === 'not_found' ? 404 : 422)));
        }
        case 'bday_wishes':
            json_out(['ok' => true, 'wishes' => BirthdayGifts::wishQueue((string) ($_GET['status'] ?? 'held')), 'me' => strtolower(av_admin_actor())]);
        case 'bday_wish_decide': {
            /* Held wishes (ADR 0108): pass on or decline; nobody decides a wish they sent or one sent to them. */
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $do = (string) ($body['do'] ?? '');
            if (!in_array($do, ['release', 'decline'], true)) json_out(['ok' => false, 'error' => 'Unknown decision.'], 422);
            $r = BirthdayGifts::decideWish((int) ($body['id'] ?? 0), $do === 'release', av_admin_actor());
            json_out($r, $r['ok'] ? 200 : (($r['code'] ?? '') === 'own' ? 403 : (($r['code'] ?? '') === 'not_found' ? 404 : 422)));
        }
        case 'profile_reviews':
            json_out(['ok' => true, 'changes' => ProfileReview::queue((string) ($_GET['status'] ?? 'held')), 'me' => strtolower(av_admin_actor())]);
        case 'profile_review_decide': {
            /* A member's profile change waiting for a person (ADR 0146): save it or decline it with a reason. Nobody decides their own. */
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $do = (string) ($body['do'] ?? '');
            if (!in_array($do, ['apply', 'decline'], true)) json_out(['ok' => false, 'error' => 'Unknown decision.'], 422);
            $r = ProfileReview::decide((int) ($body['id'] ?? 0), $do === 'apply', av_admin_actor(), (string) ($body['note'] ?? ''));
            json_out($r, $r['ok'] ? 200 : (($r['code'] ?? '') === 'own' ? 403 : (($r['code'] ?? '') === 'not_found' ? 404 : 422)));
        }
        case 'bday_payouts':
            $me = class_exists('LmsAuth') ? (LmsAuth::user() ?: []) : [];
            json_out(['ok' => true, 'payouts' => BirthdayGifts::queue((string) ($_GET['status'] ?? 'open')), 'me' => (int) ($me['id'] ?? 0)]);
        case 'bday_payout_decide':
            /* Two people: one approves, another records the bank transfer; nobody decides their own (BirthdayGifts). */
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $me = class_exists('LmsAuth') ? (LmsAuth::user() ?: []) : [];
            $meId = (int) ($me['id'] ?? 0);
            if ($meId <= 0) json_out(['ok' => false, 'error' => 'Sign in with your member account to decide payouts.'], 403);
            $wid = (int) ($body['id'] ?? 0);
            $r = match ((string) ($body['do'] ?? '')) {
                'approve' => BirthdayGifts::approve($wid, $meId, av_admin_actor()),
                'reject'  => BirthdayGifts::reject($wid, $meId, av_admin_actor(), (string) ($body['note'] ?? '')),
                'paid'    => BirthdayGifts::markPaid($wid, $meId, av_admin_actor(), (string) ($body['note'] ?? '')),
                default   => ['ok' => false, 'error' => 'Unknown decision.'],
            };
            json_out($r, $r['ok'] ? 200 : (in_array($r['code'] ?? '', ['own', 'same_person'], true) ? 403 : 422));
        case 'offline_decide':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $oid = (int) ($body['id'] ?? 0);
            $r = match ((string) ($body['do'] ?? '')) {
                'verify'   => OfflinePayments::verify($oid, av_admin_actor()),
                'reject'   => OfflinePayments::reject($oid, (string) ($body['note'] ?? ''), av_admin_actor()),
                'override' => OfflinePayments::override($oid, (string) ($body['note'] ?? ''), av_admin_actor(), $role),
                'confirm'  => OfflinePayments::confirm($oid, (string) ($body['note'] ?? ''), av_admin_actor(), $role),
                default    => ['ok' => false, 'error' => 'Unknown decision.'],
            };
            json_out($r, $r['ok'] ? 200 : (in_array($r['code'] ?? '', ['superadmin_only', 'admin_only'], true) ? 403 : 422));
        /* ── The donations ledger and donors (lib/Donations.php) — Money access, gated above ── */
        case 'donations_list': {
            $f = array_intersect_key($_GET, array_flip(['q', 'campaign', 'type', 'from', 'to', 'email', 'page', 'page_size']));
            $d = Donations::read();
            json_out(['ok' => true] + Donations::ledger($f) + ['campaigns' => array_keys((array) ($d['campaigns'] ?? [])), 'summary' => Donations::summary()]);
        }
        case 'donations_donors':
            json_out(['ok' => true] + Donations::donors((string) ($_GET['segment'] ?? 'all'), (string) ($_GET['q'] ?? '')));
        case 'donations_export': {
            $f = array_intersect_key($_GET, array_flip(['q', 'campaign', 'type', 'from', 'to', 'email']));
            $rows = Donations::ledgerAll($f);
            /* A list of donors with their emails leaves the building: who took it, and how many, is kept. */
            AdminAudit::log('money', 'donations_export', count($rows) . ' gifts', 'Exported ' . count($rows) . ' gifts to CSV');
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="donations-' . date('Y-m-d') . '.csv"');
            header('Cache-Control: no-store, private');
            $out = fopen('php://output', 'w');
            /* Through Csv:: like every export: a donor typed their own name, and a cell starting = + - @ (or a tab) must not run in a spreadsheet. */
            Csv::put($out, ['Date', 'Reference', 'Donor', 'Email', 'Amount', 'Currency', 'Appeal', 'Kind', 'How often', 'On the wall', 'Recorded by', 'Confirmed by']);
            foreach ($rows as $r) Csv::put($out, [substr($r['given_at'], 0, 10), $r['reference'], $r['name'], $r['email'], number_format($r['amount'], 2, '.', ''), $r['currency'],
                $r['campaign'], $r['type'], $r['frequency'], $r['listed'] ? 'yes' : 'no', $r['recorded_by'], $r['confirmed_by']]);
            fclose($out);
            exit;
        }
        /* ── Bank-transfer gifts (lib/BankGifts.php): recorded by one admin, counted when another verifies ── */
        case 'gifts_list':
            json_out(['ok' => true, 'gifts' => BankGifts::list((string) ($_GET['status'] ?? 'pending')), 'pending' => BankGifts::pendingCount(),
                      'me' => strtolower(av_admin_actor()), 'campaigns' => array_keys((array) (Donations::read()['campaigns'] ?? []))]);
        case 'gifts_submit':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = BankGifts::submit($body, av_admin_actor());
            json_out($r, $r['ok'] ? 200 : (($r['code'] ?? '') === 'no_actor' ? 403 : 422));
        case 'gifts_decide':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $gid = (int) ($body['id'] ?? 0);
            $r = match ((string) ($body['do'] ?? '')) {
                'verify'   => BankGifts::verify($gid, av_admin_actor()),
                'reject'   => BankGifts::reject($gid, (string) ($body['note'] ?? ''), av_admin_actor()),
                'withdraw' => BankGifts::withdraw($gid, av_admin_actor()),
                default    => ['ok' => false, 'error' => 'Unknown decision.'],
            };
            json_out($r, $r['ok'] ? 200 : (in_array($r['code'] ?? '', ['no_actor', 'own_submission', 'not_yours'], true) ? 403 : 422));
        /* ── Many members, one declared action ── */
        /* ── Volunteer projects (lib/VolunteerProjects.php) ── */
        case 'vol_projects':
            json_out(['ok' => true, 'projects' => VolunteerProjects::projects(false), 'types' => VolunteerProjects::TYPES]);
        case 'vol_project_save':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = VolunteerProjects::saveProject($body, av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        case 'vol_project_members':
            json_out(['ok' => true, 'volunteers' => VolunteerProjects::volunteersOf((int) ($_GET['id'] ?? 0))]);
        case 'vol_unassign':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            json_out(VolunteerProjects::unassign((int) ($body['id'] ?? 0), (int) ($body['project_id'] ?? 0), (int) $memberCtx()['self_id']));
        /* ── NGG volunteers seeded from a file, linked as they sign in (lib/VolunteerSeeds.php) ── */
        case 'vol_seed_status':
            json_out(['ok' => true] + VolunteerSeeds::status());
        case 'vol_seed_import':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $parsed = VolunteerSeeds::parseCsv((string) ($body['csv'] ?? ''));
            if (!$parsed['ok']) json_out($parsed, 422);
            $apply = !empty($body['apply']);
            if ($apply && $role !== 'superadmin' && $role !== 'admin') json_out(['ok' => false, 'error' => 'Seeding volunteers needs an Admin. Anybody here can read the dry run.'], 403);
            $r = VolunteerSeeds::import($parsed['rows'], ['apply' => $apply, 'expect_digest' => (string) ($body['expect_digest'] ?? ''),
                'source' => mb_substr((string) ($body['source'] ?? ''), 0, 200), 'actor' => av_admin_actor()]);
            json_out($r, $r['ok'] ? 200 : 422);
        case 'roster_ids':
            json_out(['ok' => true] + MemberRoster::ids(array_intersect_key($_GET, array_flip(['q', 'role', 'status', 'centre', 'level', 'missing', 'kind', 'volunteer', 'membership', 'segment', 'work_role']))));
        case 'roster_bulk':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = $runMemberOp('roster_bulk', $body, av_admin_actor(), $memberCtx());
            json_out($r, $r['ok'] ? 200 : 422);
        /* ── CACENTRE on site (lib/CacOnsite.php, ADR 0087) ── */
        case 'member_onsite':
            if (isset($_GET['id'])) json_out(['ok' => true, 'state' => CacOnsite::state((int) $_GET['id']), 'modes' => CacOnsite::MODES]);
            json_out(['ok' => true, 'roster' => CacOnsite::roster(), 'modes' => CacOnsite::MODES, 'gate_days' => CacOnsite::gateDays(), 'window' => CacOnsite::GATE_WINDOW]);
        case 'member_onsite_set':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $mid = (int) ($body['id'] ?? 0);
            if (!$lms->memberById($mid)) json_out(['ok' => false, 'error' => 'No such member.'], 404);
            $r = CacOnsite::set($mid, (string) ($body['mode'] ?? ''), (string) ($body['note'] ?? ''), av_admin_actor(), $memberCtx()['self_id']);
            json_out($r, $r['ok'] ? 200 : (($r['code'] ?? '') === 'own_record' ? 403 : 422));
        case 'roster_timeline':
            json_out(['ok' => true, 'events' => MemberRoster::timeline((int) ($_GET['id'] ?? 0))]);
        case 'roster_import_runs':
            json_out(['ok' => true, 'runs' => MemberRoster::importRuns()]);
        case 'roster_import_undo': {
            /* A whole run undone with one reason; Admin, like applying it. */
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            if ($role !== 'superadmin' && $role !== 'admin') json_out(['ok' => false, 'error' => 'Undoing an import needs an Admin.'], 403);
            $r = MemberRoster::undoImport((int) ($body['id'] ?? 0), (string) ($body['reason'] ?? ''), av_admin_actor(), $memberCtx());
            json_out($r, $r['ok'] ? 200 : (!empty($r['held']) ? 202 : 422));
        }
        case 'roster_import':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            /* The file as ONE value (csv), for the reason parseCsv gives. */
            $parsed = MemberRoster::parseCsv((string) ($body['csv'] ?? ''));
            if (!$parsed['ok']) json_out($parsed, 422);
            $apply = !empty($body['apply']);
            if ($apply && $role !== 'superadmin' && $role !== 'admin') json_out(['ok' => false, 'error' => 'Importing members needs an Admin. Anybody here can read the dry run.'], 403);
            $r = MemberRoster::import($parsed['rows'], ['apply' => $apply, 'expect_digest' => (string) ($body['expect_digest'] ?? ''),
                'overwrite' => !empty($body['overwrite']), 'card_format' => (string) ($body['card_format'] ?? ''), 'id_format' => (string) ($body['id_format'] ?? ''),
                'source' => mb_substr((string) ($body['source'] ?? ''), 0, 200), 'actor' => av_admin_actor(), 'ctx' => $memberCtx()]);
            json_out($r + ['columns' => $parsed['columns'], 'unknown_columns' => $parsed['unknown_columns']], $r['ok'] ? 200 : 422);
        case 'card_formats':
            $o = ['ok' => true, 'formats' => MemberCards::formats()];
            if (isset($_GET['example'], $_GET['number'])) $o['derived'] = MemberCards::fromExample((string) $_GET['example'], (string) $_GET['number']);
            if (isset($_GET['template'], $_GET['mask'], $_GET['sample'])) {
                $f = ['id' => 'test', 'template' => (string) $_GET['template'], 'mask' => (string) $_GET['mask']];
                $c = MemberCards::compile($f);
                $o['test'] = $c['ok'] ? ['ok' => true, 'decodes' => MemberCards::decode($f, (string) $_GET['sample'])] : $c;
            }
            json_out($o);
        case 'id_format_save':
            /* The importer's own ID: what one looks like, from an example. Admin,
               like applying the import it is for; a general card format stays
               with a Super Admin (card_format_save). */
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = MemberCards::saveIdFormat((string) ($body['example'] ?? ''), (string) ($body['label'] ?? ''), (string) ($body['mask'] ?? ''), av_admin_actor());
            if ($r['ok']) $lms->audit('card.id_format', (string) $r['format']['id'], $r['format']['mask'] . ' · e.g. ' . $r['format']['example'], av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        case 'card_format_save':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = MemberCards::saveFormat($body, av_admin_actor());
            if ($r['ok']) $lms->audit('card.format', (string) $r['format']['id'], $r['format']['template'] . ' · ' . $r['format']['mask'], av_admin_actor());
            json_out($r, $r['ok'] ? 200 : 422);
        case 'card_reissue':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $mid = (int) ($body['id'] ?? 0);
            $m = MemberRoster::get($mid);
            if (!$m) json_out(['ok' => false, 'error' => 'No such member.'], 404);
            /* Your own card, like your own record, is another admin's to change (audit, 2026-12-23). */
            if ($mid === $memberCtx()['self_id'] && !AdminRoles::alone(av_admin_actor(), 'ngv', 'Reissued their own card', $mid)) json_out(['ok' => false, 'code' => 'own_account', 'error' => 'Another admin reissues your own card.'], 403);
            $code = MemberCards::issue($mid, av_admin_actor(), 'reissue');
            if (!empty($body['void_printed'])) MemberCards::voidPrinted($mid);
            $lms->audit('card.reissue', (string) $m['email'], !empty($body['void_printed']) ? 'old printed cards retired' : '', av_admin_actor());
            json_out(['ok' => true, 'code' => $code, 'cards' => MemberCards::of($mid)]);
        case 'cards_backfill':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = MemberCards::backfill(av_admin_actor(), (int) ($body['limit'] ?? 200));
            if ($r['issued']) $lms->audit('card.backfill', '', $r['issued'] . ' cards · ' . $r['remaining'] . ' left', av_admin_actor());
            json_out(['ok' => true] + $r);
        case 'card_photo_get':
            $mid = (int) ($_GET['id'] ?? 0);
            json_out(['ok' => true] + CardPhoto::of($mid) + ['min' => [CardPhoto::MIN_W, CardPhoto::MIN_H], 'save' => [CardPhoto::SAVE_W, CardPhoto::SAVE_H],
                      'ai' => class_exists('Gemini') && Gemini::configured()]);
        case 'card_photo_measure':
            /* Where the head is, so the crop editor opens framed (Gemini). */
            if ($method !== 'POST' || empty($_FILES['file'])) json_out(['ok' => false, 'error' => 'No photo.'], 400);
            if ((int) $_FILES['file']['size'] > 4 * 1048576) json_out(['ok' => false, 'error' => 'Too large to measure.'], 413);
            json_out(CardPhoto::measure((string) file_get_contents((string) $_FILES['file']['tmp_name'])));
        case 'card_photo_save':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            if (empty($_FILES['file'])) json_out(['ok' => false, 'error' => 'No photo arrived. The upload may be over the host’s post_max_size (' . ini_get('post_max_size') . ').'], 400);
            try { json_out(CardPhoto::save((int) ($_POST['id'] ?? 0), $_FILES['file'], av_admin_actor())); }
            catch (Throwable $e) { error_log('[card-photo] ' . $e); json_out(['ok' => false, 'error' => 'The photo was not saved: ' . $e->getMessage()], 500); }
        case 'card_photo_clear':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            try { json_out(CardPhoto::clear((int) ($body['id'] ?? 0), av_admin_actor())); }
            catch (Throwable $e) { error_log('[card-photo] ' . $e); json_out(['ok' => false, 'error' => 'Not removed: ' . $e->getMessage()], 500); }
        case 'card_role_save':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            if ((int) ($body['id'] ?? 0) === $memberCtx()['self_id'] && !AdminRoles::alone(av_admin_actor(), 'ngv', 'Set the title on their own card', (int) ($body['id'] ?? 0))) json_out(['ok' => false, 'code' => 'own_account', 'error' => 'Another admin sets the title on your own card.'], 403);
            try { json_out(CardPhoto::setRole((int) ($body['id'] ?? 0), (string) ($body['role'] ?? ''), av_admin_actor())); }
            catch (Throwable $e) { error_log('[card-photo] ' . $e); json_out(['ok' => false, 'error' => 'The title was not saved: ' . $e->getMessage()], 500); }
        case 'member_seed':
            /* The founding members again (lib/MemberSeed.php). Idempotent. */
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            json_out(MemberSeed::run(av_admin_actor()));

        case 'team_register':
            /* The Leadership & Personnel Register again (lib/TeamRegister.php). Idempotent. */
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            json_out(TeamRegister::run(av_admin_actor()));

        case 'mem_create':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            /* The member desk's create: validated, guarded, a gate card issued. */
            $email = (string) ($body['email'] ?? '');
            $res = MemberRoster::create(['name' => (string) ($body['name'] ?? '') ?: ucfirst(explode('@', $email)[0]), 'email' => $email,
                                         'role' => (string) ($body['role'] ?? 'member')], av_admin_actor(), 'studio', $memberCtx());
            json_out($res, !empty($res['ok']) ? 200 : (isset($res['code']) ? 403 : 422));

        /* ══ Media library (lib/Media.php) ══ */
        case 'media_list':
            json_out(['ok' => true] + Media::list((string) ($_GET['kind'] ?? ''), (string) ($_GET['q'] ?? ''), (int) ($_GET['page'] ?? 1)));
        case 'media_start':
            json_out(Media::start((string) ($body['name'] ?? ''), (int) ($body['size'] ?? 0), av_admin_actor()));
        case 'media_chunk':
            $raw = base64_decode((string) ($body['data'] ?? ''), true);
            if ($raw === false) json_out(['ok' => false, 'error' => 'A piece arrived damaged.'], 400);
            json_out(Media::chunk((string) ($body['token'] ?? ''), (int) ($body['index'] ?? -1), $raw));
        case 'media_finish':
            json_out(Media::finish((string) ($body['token'] ?? ''), (string) ($body['alt'] ?? '')));
        case 'media_describe':
            json_out(Media::describe((int) ($body['id'] ?? 0), (string) ($body['alt'] ?? ''), (string) ($body['name'] ?? '')));
        case 'media_edit':
            json_out(Media::edit((int) ($body['id'] ?? 0), (array) ($body['ops'] ?? []), av_admin_actor()));
        case 'media_revert':
            json_out(Media::revert((int) ($body['id'] ?? 0), av_admin_actor()));
        case 'media_delete':
            json_out(Media::delete((int) ($body['id'] ?? 0)));

        /* ══ Site content (lib/Cms.php): the hero, every page, the site details ══
           One store and one life for each: draft → (review) → publish now or
           on a schedule; every save and publish is a revision that can be
           compared and put back. Editors draft and send for review; admins
           publish, schedule and approve ($managementOnly). */
        case 'cms_overview':
            json_out(['ok' => true, 'docs' => Cms::overview(), 'can_publish' => $role !== 'editor']);
        case 'cms_get':
            $ref = (string) ($_GET['ref'] ?? '');
            if (!Cms::known($ref)) json_out(['ok' => false, 'error' => 'That is not something the Studio edits.'], 404);
            $doc = Cms::doc($ref);
            $out = ['ok' => true, 'ref' => $ref, 'type' => Cms::type($ref), 'title' => Cms::title($ref), 'href' => Cms::href($ref),
                'preview' => Cms::previewUrl($ref), 'state' => $doc['state'] ?: 'live', 'note' => (string) $doc['note'],
                'submitted_by' => $doc['submitted_by'], 'scheduled_at' => $doc['scheduled_at'], 'updated_by' => $doc['updated_by'], 'updated_at' => $doc['updated_at'],
                'live' => Cms::liveOf($ref) ?? (Cms::type($ref) === 'site' ? SiteSettings::defaults() : []), 'draft' => Cms::draft($ref),
                'timeline' => Cms::timeline($ref, 40), 'can_publish' => $role !== 'editor'];
            if ($out['type'] === 'page') {
                $pf = substr($ref, 5);
                $out['fields'] = SitePages::fields($pf);
                $out['seo'] = SitePages::seo((string) @file_get_contents(SitePages::path($pf)));
                $out['writable'] = is_writable(SitePages::path($pf));
                $out['draft'] = (object) ($out['draft'] ?? []);
            }
            if ($out['type'] === 'site') $out['socials'] = array_map(static fn($x) => $x[0], SiteSettings::SOCIALS);
            json_out($out);
        case 'cms_save':
            json_out(Cms::save((string) ($body['ref'] ?? ''), (array) ($body['data'] ?? []), av_admin_actor()));
        case 'cms_discard':
            json_out(Cms::discard((string) ($body['ref'] ?? ''), av_admin_actor()));
        case 'cms_submit':
            json_out(Cms::submit((string) ($body['ref'] ?? ''), av_admin_actor(), (string) ($body['note'] ?? '')));
        case 'cms_reject':
            json_out(Cms::reject((string) ($body['ref'] ?? ''), av_admin_actor(), (string) ($body['note'] ?? '')));
        case 'cms_publish':
            json_out(Cms::publish((string) ($body['ref'] ?? ''), av_admin_actor(), (string) ($body['note'] ?? '')));
        case 'cms_schedule':
            json_out(Cms::schedule((string) ($body['ref'] ?? ''), (string) ($body['at'] ?? ''), av_admin_actor()));
        case 'cms_unschedule':
            json_out(Cms::unschedule((string) ($body['ref'] ?? ''), av_admin_actor()));
        case 'cms_restore':
            json_out(Cms::restore((string) ($body['ref'] ?? ''), (int) ($body['revision'] ?? 0), av_admin_actor()));
        case 'cms_compare':
            $ref = (string) ($_GET['ref'] ?? '');
            if (!Cms::known($ref)) json_out(['ok' => false, 'error' => 'That is not something the Studio edits.'], 404);
            json_out(Cms::compare($ref, (string) ($_GET['a'] ?? 'live'), (string) ($_GET['b'] ?? 'draft')));

        case 'get':
            $slug = preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($_GET['slug'] ?? '')));
            $a = $slug ? $repo->getRaw($slug) : null;
            if (!$a) json_out(['ok' => false, 'error' => 'Not found.'], 404);
            json_out(['ok' => true, 'article' => $a]);

        case 'upload':
            if ($method !== 'POST' || empty($_FILES['file'])) json_out(['ok' => false, 'error' => 'No file.'], 400);
            $f = $_FILES['file'];
            /* The host's own limit refuses a big video before this code sees it; say so plainly. */
            if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true))
                json_out(['ok' => false, 'error' => 'Too large for this server (limit ' . ini_get('upload_max_filesize') . '). Upload the video to YouTube, Vimeo or Loom and paste its link instead.'], 413);
            if ($f['error'] !== UPLOAD_ERR_OK) json_out(['ok' => false, 'error' => 'Upload error.'], 400);
            $mime = Storage::mime($f['tmp_name']);
            $imageOk = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'];
            $docOk   = ['application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                        'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        'application/vnd.ms-powerpoint', 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                        'text/plain', 'text/csv'];
            $audioOk = ['audio/mpeg', 'audio/mp3', 'audio/mp4', 'audio/x-m4a', 'audio/aac', 'audio/ogg', 'audio/wav', 'audio/x-wav', 'audio/webm'];
            // finfo sometimes reports a headerless MP3/M4A as octet-stream — allow it
            // through only when the extension is a known audio type (extension-gated).
            $ext      = strtolower((string) pathinfo((string) $f['name'], PATHINFO_EXTENSION));
            $isAudio  = in_array($mime, $audioOk, true)
                     || ($mime === 'application/octet-stream' && in_array($ext, ['mp3', 'm4a', 'aac', 'ogg', 'oga', 'wav'], true));
            // Audio narrations can be large; everything else stays at 25 MB.
            $videoOk = ['video/mp4', 'video/webm', 'video/quicktime', 'video/ogg', 'video/x-m4v'];
            $isVideo = in_array($mime, $videoOk, true);
            /* WebVTT is plain text to finfo; the extension and the header line say it is captions. */
            $isVtt = $ext === 'vtt' && in_array($mime, ['text/plain', 'text/vtt'], true)
                  && str_starts_with(ltrim((string) @file_get_contents($f['tmp_name'], false, null, 0, 16), "\xEF\xBB\xBF"), 'WEBVTT');
            // Course video is large; narrations next; everything else stays at 25 MB.
            $cap = $isVideo ? 500 : ($isAudio ? 60 : 25);
            if ($f['size'] > $cap * 1024 * 1024) json_out(['ok' => false, 'error' => 'Max ' . $cap . ' MB.'], 413);
            if (!$isAudio && !$isVideo && !$isVtt && !in_array($mime, array_merge($imageOk, $docOk), true)) json_out(['ok' => false, 'error' => 'Unsupported file type.'], 415);
            // images/audio → Cloudinary (resource_type auto), documents → Drive (each with a local fallback)
            $res = Storage::put($f['tmp_name'], $f['name'], 'auto');
            /* A local image gets its common thumbnails now, so the first page to
               show it does not wait on the resize. Cloudinary resizes itself. */
            if (in_array($mime, $imageOk, true) && str_starts_with((string) ($res['url'] ?? ''), '/uploads/')) {
                foreach ([160, 640] as $tw) { try { Thumbs::make((string) $res['url'], $tw); } catch (Throwable $e) { /* made on first view instead */ } }
            }
            json_out(['ok' => true, 'url' => $res['url'], 'location' => $res['url'], 'provider' => $res['provider'], 'kind' => $res['kind'] ?? ($isVideo || $isVtt ? 'media' : ($isAudio ? 'audio' : 'image'))]);

        case 'save':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $title = trim((string) ($body['title'] ?? ''));
            if ($title === '') json_out(['ok' => false, 'error' => 'A title is required.'], 422);
            // Embed providers, then sanitize, then derive the TOC.
            $raw = (string) ($body['body_html'] ?? '');
            $clean = Embeds::sanitize(Embeds::embedify($raw));
            [$cleanBody, $sections] = extract_sections($clean);
            $words = str_word_count(strip_tags($cleanBody));
            $read = max(1, (int) ($body['read_minutes'] ?? 0)) ?: max(1, (int) round($words / 200));
            $pubTs = strtotime(trim((string) ($body['published_at'] ?? ''))) ?: time();
            try {
                $slug = $repo->save([
                    // The reference code identifies the entry being edited, so
                    // correcting the slug renames it rather than creating a second copy.
                    'ref_code' => (string) ($body['ref_code'] ?? ''),
                    'slug' => trim((string) ($body['slug'] ?? '')) ?: $title, 'title' => $title,
                    'dek' => trim((string) ($body['dek'] ?? '')), 'category' => trim((string) ($body['category'] ?? 'Dispatch')),
                    // Rendered as markup on the public article page (a byline may carry a
                    // link), so it gets the same sanitizer the body does rather than
                    // being trusted because the field name ends in _html.
                    'authors_html' => Embeds::sanitize(trim((string) ($body['authors_html'] ?? 'The Afrovanguard Team'))),
                    'published' => date('M j, Y', $pubTs), 'published_at' => date('Y-m-d', $pubTs),
                    'read_minutes' => $read, 'gradient' => av_card_gradient((string) ($body['gradient'] ?? '')),
                    'mc_title' => trim((string) ($body['mc_title'] ?? $title)),
                    // Asset URLs are validated on the way in, not just escaped on the
                    // way out: these land in `style="background-image:url('…')"` and in
                    // `src`, and an editor can write them (audit finding H-2).
                    'cover_url' => av_safe_asset_url((string) ($body['cover_url'] ?? '')),
                    'og_image' => av_safe_asset_url((string) ($body['og_image'] ?? '')), 'body_html' => $cleanBody,
                    'audio_url' => av_safe_asset_url((string) ($body['audio_url'] ?? '')),
                    'featured' => !empty($body['featured']), 'status' => ($body['status'] ?? 'draft') === 'published' ? 'published' : 'draft',
                    'format' => (string) ($body['format'] ?? 'standard'),
                    'series' => trim((string) ($body['series'] ?? '')), 'series_part' => (int) ($body['series_part'] ?? 0),
                    'sections' => $sections, 'related' => array_values(array_filter((array) ($body['related'] ?? []))),
                ]);
            } catch (RuntimeException $ex) {
                if (strncmp($ex->getMessage(), 'slug-taken:', 11) !== 0) throw $ex;
                json_out(['ok' => false, 'error' => trim(substr($ex->getMessage(), 11))], 422);
            }
            Sitemap::rebuild();
            $saved = $repo->bySlug($slug, true);
            json_out(['ok' => true, 'slug' => $slug, 'url' => diary_url($slug . '/'), 'sections' => $sections,
                      'ref_code' => (string) ($saved['ref_code'] ?? '')]);

        case 'delete':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $okd = $repo->delete(preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['slug'] ?? ''))));
            if ($okd) Sitemap::rebuild();
            json_out(['ok' => $okd]);

        /* ── Vanguard Diary — member-submission moderation ──
           Only public submissions surface here; private/event entries never do. */
        case 'mod_queue':
            json_out(['ok' => true, 'entries' => $noEmails((new DiaryJournal())->pendingPublic())]);
        case 'mod_approve':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $res = (new DiaryJournal())->approve((int) ($body['id'] ?? 0), $repo); // promotes into the feed
            if (!empty($res['ok'])) { Sitemap::rebuild(); $res['url'] = diary_url($res['slug'] . '/'); }
            json_out($res, !empty($res['ok']) ? 200 : 404);
        case 'mod_reject':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $okr = (new DiaryJournal())->reject((int) ($body['id'] ?? 0), (string) ($body['note'] ?? ''));
            json_out($okr ? ['ok' => true] : ['ok' => false, 'error' => 'Entry not found or already handled.'], $okr ? 200 : 404);

        /* ── Diary comments — the moderation queue ──
           Nothing a reader writes is public until it passes through here. */
        case 'dc_queue':
            json_out(['ok' => true, 'comments' => $noEmails($repo->moderationQueue(200)), 'count' => $repo->moderationCount()]);
        case 'dc_publish':
        case 'dc_remove': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $id = (int) ($body['id'] ?? 0);
            if ($id <= 0) json_out(['ok' => false, 'error' => 'Which comment?'], 422);
            $to = $action === 'dc_publish' ? 'published' : 'removed';
            if (!$repo->setCommentStatus($id, $to)) json_out(['ok' => false, 'error' => 'Could not update that comment.'], 500);
            $lms->audit('diary_comment_' . ($to === 'published' ? 'publish' : 'remove'), (string) $id, '');
            json_out(['ok' => true, 'status' => $to, 'count' => $repo->moderationCount()]);
        }

        /* ── Academy ── */
        case 'ac_list': {
            $leads = CourseTeam::leadsByCourse();
            /* Each row carries a thumbnail URL: the list shows covers 64 px wide,
               and loading each upload at full size was the whole of this page's
               weight (52 MB for 46 courses on a test catalogue). */
            $rows = $ac->allForAdmin();
            $lst = (new LmsCourseware(null, $lms))->stats(array_column($rows, 'id'));   // grouped: four queries for the whole list
            foreach ($rows as &$r) {
                $r['cover_thumb'] = Thumbs::url((string) ($r['cover_url'] ?? ''), 160);
                $r['items'] = $lst[(int) $r['id']]['lessons'] ?? 0;
                $r['learners'] = $lst[(int) $r['id']]['enrolled'] ?? 0;
                $r['has_lead'] = isset($leads[(int) $r['id']]);
            }
            unset($r);
            json_out(['ok' => true, 'courses' => $rows]);
        }
        case 'ac_overview': {
            $pdo = Database::pdo();
            $cnt = function (string $sql) use ($pdo): int { try { return (int) $pdo->query($sql)->fetchColumn(); } catch (Throwable $e) { return 0; } };
            json_out(['ok' => true, 'stats' => [
                'courses_total'     => $cnt("SELECT COUNT(*) FROM courses"),
                'courses_published' => $cnt("SELECT COUNT(*) FROM courses WHERE status='published'"),
                'courses_draft'     => $cnt("SELECT COUNT(*) FROM courses WHERE status<>'published'"),
                'modules'           => $cnt("SELECT COUNT(*) FROM modules"),
                'lessons'           => $cnt("SELECT COUNT(*) FROM lessons"),
                'enrolments'        => $cnt("SELECT COUNT(*) FROM course_enrolment"),
                'applications'      => $cnt("SELECT COUNT(*) FROM enrollments"),
                'certificates'      => $cnt("SELECT COUNT(*) FROM certificates"),
                'members'           => Membership::counts()['member'],   // the Academy's "active memberships": accounts paying dues now, not rows
            ]]);
        }
        case 'purge_demo':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            json_out(['ok' => true, 'removed' => Database::purgeDemoContent()]);
        case 'ac_roster': {
            $cs = $ac->bySlug(preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($_GET['slug'] ?? ''))), true);
            if (!$cs) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            $rst = in_array($_GET['state'] ?? '', ['not_started', 'in_progress', 'finished', 'certified'], true) ? (string) $_GET['state'] : '';
            json_out(['ok' => true, 'course' => ['slug' => $cs['slug'], 'title' => $cs['title'], 'lessons' => $lms->lessonCount((int) $cs['id']), 'enrolled' => $lms->enrolledCount((int) $cs['id'])],
                      'roster' => $lms->roster((int) $cs['id'], 300, (string) ($_GET['q'] ?? ''), $rst)]);
        }
        case 'ac_export': {
            $cs = $ac->bySlug(preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($_GET['slug'] ?? ''))), true);
            if (!$cs) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            $lms->audit('ac_export', (string) $cs['slug'], 'roster CSV');
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="roster-' . preg_replace('/[^a-z0-9\-]/', '', (string) $cs['slug']) . '.csv"');
            $out = fopen('php://output', 'w');
            Csv::put($out, ['Name', 'Email', 'Enrolled', 'Lessons done', 'Progress %', 'Certified', 'Last active']);
            foreach ($lms->roster((int) $cs['id'], 5000) as $r) {
                Csv::put($out, [$r['name'], $r['email'], $r['enrolled_at'] ?? '', $r['done'], $r['pct'], $r['certified'] ? 'yes' : 'no', $r['last_active'] ?? '']);
            }
            fclose($out); exit;
        }
        /* ── Curriculum reordering ── */
        case 'mod_reorder': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $cs = $ac->bySlug(preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['course'] ?? ''))), true);
            if (!$cs) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            $lms->reorderModules((int) $cs['id'], array_map('intval', (array) ($body['ids'] ?? [])));
            json_out(['ok' => true]);
        }
        case 'lesson_reorder':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $lms->reorderLessons((int) ($body['module_id'] ?? 0), array_map('intval', (array) ($body['ids'] ?? [])));
            json_out(['ok' => true]);
        /* ── Per-learner management ── */
        case 'roster_enrol': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $cs = $ac->bySlug(preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['course'] ?? ''))), true);
            if (!$cs) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            $u = $lms->findUserByEmail((string) ($body['email'] ?? ''));
            if (!$u) json_out(['ok' => false, 'error' => 'No Academy account exists for that email yet.'], 404);
            $lms->enrol((int) $u['id'], (int) $cs['id']);
            json_out(['ok' => true]);
        }
        case 'roster_unenrol': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $cs = $ac->bySlug(preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['course'] ?? ''))), true);
            if (!$cs) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            $r = LearnerActions::unenrol($lms, (int) ($body['user_id'] ?? 0), $cs, (string) ($body['reason'] ?? ''), (int) $memberCtx()['self_id']);
            json_out($r, empty($r['ok']) ? 400 : 200);
        }
        case 'roster_reset': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $cs = $ac->bySlug(preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['course'] ?? ''))), true);
            if (!$cs) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            $r = LearnerActions::resetProgress($lms, (int) ($body['user_id'] ?? 0), $cs, (string) ($body['reason'] ?? ''), (int) $memberCtx()['self_id']);
            json_out($r, empty($r['ok']) ? 400 : 200);
        }
        /* The course roster's two certificate buttons: LearnerActions refuses
           one's own account and tells the learner; the register (lib/CertRegister.php)
           makes the change: a reason is required, an issue checks the requirements
           unless overridden, a revoke never deletes, and both are audited. */
        case 'cert_issue': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $cs = $ac->bySlug(preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['course'] ?? ''))), true);
            if (!$cs) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            $r = LearnerActions::issueCertificate($lms, (int) ($body['user_id'] ?? 0), $cs, (int) $memberCtx()['self_id'], (string) ($body['reason'] ?? ''), !empty($body['override']), (string) ($body['override_reason'] ?? ''));
            json_out($r, !empty($r['ok']) ? 200 : (($r['code'] ?? '') === 'own_account' ? 403 : 422));
        }
        case 'cert_revoke': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $cs = $ac->bySlug(preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['course'] ?? ''))), true);
            if (!$cs) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            $r = LearnerActions::revokeCertificate($lms, (int) ($body['user_id'] ?? 0), $cs, (string) ($body['reason'] ?? ''), (int) $memberCtx()['self_id']);
            json_out($r, !empty($r['ok']) ? 200 : (($r['code'] ?? '') === 'own_account' ? 403 : (($r['code'] ?? '') === 'missing' ? 404 : 422)));
        }

        /* ══ Learners & certificates (Phase 4) ══════════════════════════════
           lib/AcademyPeople.php (one list of people with Academy progress) and
           lib/CertRegister.php (the register). Admin and above only: these name
           every learner and change their records (see $managementOnly). Opening a
           person's full record and exporting are logged (NDPA 2023). Runbook:
           docs/academy/people-and-certificates.md. */
        case 'people_list': {
            $f = array_intersect_key($_GET, array_flip(['q', 'role', 'member', 'course', 'status', 'sort', 'dir', 'page', 'per']));
            $out = ['ok' => true] + AcademyPeople::list($f);
            if (!empty($_GET['meta'])) {
                $out['courses'] = Database::pdo()->query('SELECT id, title FROM courses ORDER BY title')->fetchAll(PDO::FETCH_ASSOC) ?: [];
                $out['roles'] = array_keys(LmsAuth::ROLE_RANK);
            }
            json_out($out);
        }
        case 'people_export': {
            $f = array_intersect_key($_GET, array_flip(['q', 'role', 'member', 'course', 'status', 'sort', 'dir']));
            $rows = AcademyPeople::csvRows($f);
            /* Logged BEFORE the bytes: the handler exits when the file is sent. */
            AdminAudit::log('academy', 'people_export', 'learners CSV', count($rows) - 1 . ' people · filters ' . json_encode($f, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            header('Content-Type: text/csv; charset=utf-8');
            header('Cache-Control: no-store');
            header('Content-Disposition: attachment; filename="academy-learners-' . gmdate('Y-m-d') . '.csv"');
            $out = fopen('php://output', 'w');
            foreach ($rows as $r) Csv::put($out, $r);
            fclose($out); exit;
        }
        case 'people_get': {
            $pid = (int) ($_GET['id'] ?? 0);
            $p = AcademyPeople::person($pid);
            if (!$p) json_out(['ok' => false, 'error' => 'No such person.'], 404);
            AdminAudit::log('academy', 'people_view', 'user#' . $pid, 'Opened the full Academy record of ' . $p['user']['email']);
            $p['events'] = [];
            foreach ($p['certificates'] as $c) foreach (CertRegister::events((int) $c['id'], 20) as $ev) $p['events'][] = $ev;
            json_out(['ok' => true] + $p);
        }
        /* Course-taking rules (Phase 2, lib/CourseRules + lib/QuizEngine): an
           exception for one learner on one course (lesson order, minimum time,
           or both), and giving back used quiz attempts. Each needs a written
           reason, is kept on the record and in the admin audit log. Runbook:
           docs/academy/course-taking-rules.md. */
        case 'people_rule_grant': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $ruid = (int) ($body['user_id'] ?? 0); $rcid = (int) ($body['course_id'] ?? 0);
            $r = CourseRules::grantException($ruid, $rcid, (string) ($body['kind'] ?? ''), (string) ($body['reason'] ?? ''), AdminRoles::email() ?: 'studio');
            if (!empty($r['ok'])) AdminAudit::log('academy', 'rule_exception_grant', 'user#' . $ruid, 'course#' . $rcid . ' · ' . (string) ($body['kind'] ?? '') . ' · ' . trim((string) ($body['reason'] ?? '')));
            json_out($r, !empty($r['ok']) ? 200 : (($r['code'] ?? '') === 'missing' ? 404 : 422));
        }
        case 'people_rule_revoke': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $rid = (int) ($body['id'] ?? 0);
            $r = CourseRules::revokeException($rid, (string) ($body['reason'] ?? ''), AdminRoles::email() ?: 'studio');
            if (!empty($r['ok'])) AdminAudit::log('academy', 'rule_exception_revoke', 'exception#' . $rid, trim((string) ($body['reason'] ?? '')));
            json_out($r, !empty($r['ok']) ? 200 : (($r['code'] ?? '') === 'missing' ? 404 : 422));
        }
        case 'people_quiz_reset': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $ruid = (int) ($body['user_id'] ?? 0); $rlid = (int) ($body['lesson_id'] ?? 0);
            $rl = $lms->lessonById($rlid);
            if (!$rl || !$lms->quiz($rl)) json_out(['ok' => false, 'error' => 'That item is not a quiz.'], 404);
            $r = QuizEngine::resetAttempts($ruid, $rlid, (string) ($body['reason'] ?? ''), AdminRoles::email() ?: 'studio');
            if (!empty($r['ok'])) AdminAudit::log('academy', 'quiz_attempts_reset', 'user#' . $ruid, 'lesson#' . $rlid . ' · ' . (int) $r['voided'] . ' attempt(s) voided · ' . trim((string) ($body['reason'] ?? '')));
            json_out($r, !empty($r['ok']) ? 200 : 422);
        }
        case 'creg_list': {
            $f = array_intersect_key($_GET, array_flip(['q', 'course', 'status', 'from', 'to', 'user', 'sort', 'dir', 'page', 'per']));
            $out = ['ok' => true] + CertRegister::list($f) + ['recent' => CertRegister::events(0, 15)];
            if (!empty($_GET['meta'])) $out['courses'] = Database::pdo()->query('SELECT id, title FROM courses ORDER BY title')->fetchAll(PDO::FETCH_ASSOC) ?: [];
            json_out($out);
        }
        case 'creg_events':
            json_out(['ok' => true, 'events' => CertRegister::events((int) ($_GET['id'] ?? 0), 100)]);
        case 'creg_issue': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $uid = (int) ($body['user_id'] ?? 0);
            if ($uid <= 0 && trim((string) ($body['email'] ?? '')) !== '') { $fu = $lms->findUserByEmail((string) $body['email']); $uid = $fu ? (int) $fu['id'] : 0; }
            if ($uid <= 0) json_out(['ok' => false, 'error' => 'No Academy account for that learner.'], 404);
            $cid = (int) ($body['course_id'] ?? 0);
            $r = LearnerActions::issueCertificate($lms, $uid, ['id' => $cid, 'title' => ''], (int) $memberCtx()['self_id'], (string) ($body['reason'] ?? ''), !empty($body['override']), (string) ($body['override_reason'] ?? ''));
            json_out($r, !empty($r['ok']) ? 200 : (($r['code'] ?? '') === 'own_account' ? 403 : 422));
        }
        case 'creg_revoke': case 'creg_reinstate': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = $action === 'creg_revoke' ? LearnerActions::revokeCertificateById((int) ($body['id'] ?? 0), (string) ($body['reason'] ?? ''), (int) $memberCtx()['self_id'])
                                           : LearnerActions::reinstateCertificateById((int) ($body['id'] ?? 0), (string) ($body['reason'] ?? ''), (int) $memberCtx()['self_id']);
            json_out($r, !empty($r['ok']) ? 200 : (($r['code'] ?? '') === 'missing' ? 404 : (($r['code'] ?? '') === 'own_account' ? 403 : 422)));
        }
        case 'creg_rename': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $r = CertRegister::correctName((int) ($body['id'] ?? 0), (string) ($body['name'] ?? ''), (string) ($body['reason'] ?? ''));
            json_out($r, !empty($r['ok']) ? 200 : (($r['code'] ?? '') === 'missing' ? 404 : 422));
        }
        case 'creg_file': {
            /* Staff download of anybody's certificate: PNG, or that PNG on an A4 PDF. */
            $cert = CertRegister::get((int) ($_GET['id'] ?? 0));
            if (!$cert) json_out(['ok' => false, 'error' => 'No such certificate.'], 404);
            require_once AV_ROOT . '/academy/_cert.php';
            $fmt = ($_GET['format'] ?? '') === 'pdf' ? 'pdf' : 'png';
            $content = CertRegister::content($cert);
            $tr = null;
            $png = avac_cert_render(CertRegister::printedName($cert, (string) $cert['learner']), 'course', (string) $cert['course'], (string) $cert['issued_at'], (string) $cert['serial'], $tr,
                $content['grade_line'], ['hours' => $content['hours_line'], 'outcomes' => $content['outcomes']]);
            if ($png === null) json_out(['ok' => false, 'error' => 'This server cannot draw certificates (GD or the brand fonts are missing).'], 503);
            AdminAudit::log('academy', 'cert_download', (string) $cert['serial'], 'Staff downloaded the ' . strtoupper($fmt) . (CertRegister::isRevoked($cert) ? ' (revoked certificate)' : ''));
            $fname = 'certificate-' . preg_replace('/[^A-Za-z0-9\-]/', '', (string) $cert['serial']);
            header('Cache-Control: no-store');
            if ($fmt === 'png') {
                header('Content-Type: image/png');
                header('Content-Disposition: ' . (!empty($_GET['inline']) ? 'inline' : 'attachment') . '; filename="' . $fname . '.png"');
                echo $png; exit;
            }
            $pdf = new \Dompdf\Dompdf(new \Dompdf\Options(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans', 'tempDir' => sys_get_temp_dir()]));
            $pdf->setPaper('A4', 'landscape');
            $pdf->loadHtml('<html><head><style>@page{margin:0}body{margin:0}img{width:297mm;height:209.9mm;display:block}</style></head><body>'
                . '<img src="data:image/png;base64,' . base64_encode($png) . '" alt=""></body></html>');
            $pdf->render();
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="' . $fname . '.pdf"');
            echo $pdf->output(); exit;
        }
        /* ══ end Learners & certificates ════════════════════════════════════ */

        /* ══ Panel presentations (Phase 3) ══════════════════════════════════
           lib/PanelReview.php. Admin and above only (see $managementOnly): the
           panel decides certificates. Panellists score from /academy/panels.php,
           never here. Every write lands on panel_events and lms_audit.
           Runbook: docs/academy/panel-presentations.md. */
        case 'panel_overview':
            json_out(['ok' => true, 'courses' => PanelReview::overview()]);
        case 'panel_course': {
            $pcid = (int) ($_GET['course_id'] ?? 0);
            $pco = Database::pdo()->prepare('SELECT id, title, slug FROM courses WHERE id = ?'); $pco->execute([$pcid]);
            $pcRow = $pco->fetch(PDO::FETCH_ASSOC);
            if (!$pcRow) json_out(['ok' => false, 'error' => 'No such course.'], 404);
            json_out(['ok' => true, 'course' => $pcRow] + PanelReview::courseDetail($pcid));
        }
        case 'panel_brief':
            json_out(['ok' => true, 'brief' => PanelReview::generateBrief((int) ($_GET['course_id'] ?? 0), (int) ($_GET['minutes'] ?? PanelReview::DEFAULT_DURATION))]);
        case 'panel_slides': {
            /* Staff open a learner's slides (the panel opens them from /academy/panels.php). */
            $pb = PanelReview::booking((int) ($_GET['booking_id'] ?? 0));
            $pp = $pb ? PanelReview::slidesPath($pb) : null;
            if (!$pp) json_out(['ok' => false, 'error' => 'No slides on file.'], 404);
            header('Content-Type: ' . ((string) $pb['slides_mime'] ?: 'application/octet-stream'));
            header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._ -]/', '_', (string) $pb['slides_name']) . '"');
            header('X-Content-Type-Options: nosniff'); header('Cache-Control: no-store');
            readfile($pp); exit;
        }
        case 'panel_settings_save': case 'panel_session_save': case 'panel_session_cancel': case 'panel_member_add': case 'panel_member_remove':
        case 'panel_book': case 'panel_unbook': case 'panel_conflict_decide': case 'panel_agree': case 'panel_amend': case 'panel_release':
        case 'panel_examiner_invite': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $pact = av_admin_actor();
            $puser = static function () use ($body, $lms): int {
                if ((int) ($body['user_id'] ?? 0) > 0) return (int) $body['user_id'];
                $fu = trim((string) ($body['email'] ?? '')) !== '' ? $lms->findUserByEmail((string) $body['email']) : null;
                return $fu ? (int) $fu['id'] : 0;
            };
            switch ($action) {
                case 'panel_settings_save':
                    $r = PanelReview::saveSettings((int) ($body['course_id'] ?? 0), $body, $pact); break;
                case 'panel_session_save':
                    $r = PanelReview::saveSession((int) ($body['course_id'] ?? 0), $body, $pact, (int) ($body['id'] ?? 0)); break;
                case 'panel_session_cancel':
                    $r = PanelReview::cancelSession((int) ($body['id'] ?? 0), (string) ($body['reason'] ?? ''), $pact); break;
                case 'panel_member_add':
                    $pu = $puser();
                    $r = $pu <= 0 ? ['ok' => false, 'code' => 'user', 'error' => 'No Academy account with that email. For somebody without one, invite them as an outside examiner.']
                       : PanelReview::addPanellist((int) ($body['session_id'] ?? 0), $pu, $pact);
                    break;
                case 'panel_member_remove':
                    $r = PanelReview::removePanellist((int) ($body['id'] ?? 0), (string) ($body['reason'] ?? ''), $pact); break;
                case 'panel_book':
                    $pu = $puser();
                    $r = $pu > 0 ? PanelReview::book((int) ($body['session_id'] ?? 0), $pu, $pact) : ['ok' => false, 'code' => 'user', 'error' => 'No Academy account with that email.'];
                    break;
                case 'panel_unbook':
                    $r = PanelReview::unbook((int) ($body['id'] ?? 0), (string) ($body['reason'] ?? ''), $pact); break;
                case 'panel_conflict_decide':
                    $r = PanelReview::decideConflict((int) ($body['id'] ?? 0), (string) ($body['decision'] ?? ''), (string) ($body['reason'] ?? ''), $pact); break;
                case 'panel_agree':
                    $r = PanelReview::agree((int) ($body['booking_id'] ?? 0), $body['pct'] ?? null, (string) ($body['note'] ?? ''), (string) ($body['feedback'] ?? ''), $pact); break;
                case 'panel_amend':
                    $r = PanelReview::amend((int) ($body['booking_id'] ?? 0), $body['pct'] ?? null, (string) ($body['reason'] ?? ''), (string) ($body['feedback'] ?? ''), $pact); break;
                case 'panel_release':
                    $r = PanelReview::release((int) ($body['booking_id'] ?? 0), (int) ($body['session_id'] ?? 0), $pact); break;
                default:   // panel_examiner_invite: through lib/CourseInvites, as the course's External examiner
                    if (!av_rate_ok('panel_examiner_invite', 30, 3600)) json_out(['ok' => false, 'error' => 'Too many invitations in an hour. Try again later.'], 429);
                    $r = PanelReview::inviteExaminer((int) ($body['session_id'] ?? 0), (string) ($body['email'] ?? ''), $pact);
            }
            json_out($r, !empty($r['ok']) ? 200 : (($r['code'] ?? '') === 'missing' ? 404 : 422));
        }
        /* ══ end Panel presentations ═════════════════════════════════════════ */
        case 'ac_categories': json_out(['ok' => true, 'categories' => $ac->categories()]);
        case 'ac_get':
            $cs = $ac->bySlug(preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($_GET['slug'] ?? ''))), true);
            if (!$cs) json_out(['ok' => false, 'error' => 'Not found.'], 404);
            // The team is read and changed with ac_team_* (admins only); the pass
            // mark is the grading rule's (lib/Grading::passMark), not the column's.
            $cs['has_lead'] = CourseTeam::hasLead((int) $cs['id']);
            $cs['pass_mark'] = Grading::passMark((int) $cs['id']);
            /* The course's dates in Lagos time, as the Studio's inputs take them (ADR 0077). */
            $cs['schedule'] = [];
            foreach (CourseSchedule::FIELDS as $sf) $cs['schedule'][$sf] = CourseSchedule::toLocal((string) ($cs[$sf] ?? ''));
            json_out(['ok' => true, 'course' => $cs]);
        case 'ac_save':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $t = trim((string) ($body['title'] ?? ''));
            if ($t === '') json_out(['ok' => false, 'error' => 'A title is required.'], 422);
            $cbody = Embeds::sanitize(Embeds::embedify((string) ($body['body_html'] ?? '')));
            $fields = [
                'slug' => trim((string) ($body['slug'] ?? '')) ?: $t, 'title' => $t,
                'summary' => trim((string) ($body['summary'] ?? '')), 'body_html' => $cbody,
                'cover_url' => av_safe_asset_url((string) ($body['cover_url'] ?? '')),
                'og_image' => av_safe_asset_url((string) ($body['og_image'] ?? '')),
                'category' => trim((string) ($body['category'] ?? 'Programme')), 'level' => trim((string) ($body['level'] ?? 'All levels')),
                'format' => trim((string) ($body['format'] ?? 'In-person')), 'duration' => trim((string) ($body['duration'] ?? '')),
                'price' => trim((string) ($body['price'] ?? 'Free')), 'location' => trim((string) ($body['location'] ?? 'Alimosho, Lagos')),
                'gradient' => av_card_gradient((string) ($body['gradient'] ?? '')), 'outcomes' => trim((string) ($body['outcomes'] ?? '')),
                'cta_url' => trim((string) ($body['cta_url'] ?? '')), 'featured' => !empty($body['featured']),
                'status' => ($body['status'] ?? 'draft') === 'published' ? 'published' : 'draft', 'sort' => (int) ($body['sort'] ?? 0),
                'access_type' => (string) ($body['access_type'] ?? 'open'), 'price_ngn' => (int) ($body['price_ngn'] ?? 0),
                'pass_code' => (string) ($body['pass_code'] ?? ''),
            ];
            // Course details and grading, only when the Studio sends them.
            /* The pass mark is a grading rule: only an admin sets it, through
               Grading::setPassMark (which mirrors courses.pass_mark). An editor
               saving content cannot move it. Who teaches is never set here:
               ac_save ignores instructor_email (it once made that person the
               lead, which let an editor appoint one); the team is ac_team_*. */
            foreach (['language', 'skills', 'prerequisites', 'pace_weeks', 'sequential'] as $k) {
                if (array_key_exists($k, $body)) $fields[$k] = $body[$k];
            }
            $fields['_editing'] = trim((string) ($body['editing'] ?? ''));
            /* Publishing needs every graded quiz's bank to be big enough
               (CourseRules::publishBlockers). A course already published stays so. */
            $notice = null;
            $was = $fields['_editing'] !== '' ? $ac->bySlug($fields['_editing'], true) : null;
            if ($fields['status'] === 'published' && $was && ($was['status'] ?? '') !== 'published' && ($blk = CourseRules::publishBlockers($was))) {
                $fields['status'] = (string) ($was['status'] ?? 'draft');
                $notice = 'Saved as a draft. ' . CourseRules::blockerSentence($blk);
            }
            /* Course-taking limits (attempts, wait, draw size, bank minimum, minimum
               time): a rule, like the pass mark, so not an editor's to change. */
            if (array_key_exists('rules', $body) && is_array($body['rules']) && $role !== 'editor') $fields['rules_json'] = CourseRules::encodeSettings($body['rules']);
            /* When the course is available (lib/CourseSchedule, ADR 0077): who may enrol
               and when work closes, so a rule like the pass mark: not an editor's to
               change. Checked here, in order, before anything is saved. */
            $schedFrom = $was ? CourseSchedule::times($was) : array_fill_keys(CourseSchedule::FIELDS, 0);
            $schedTo = null;
            if (array_key_exists('schedule', $body) && is_array($body['schedule'])) {
                $sv = CourseSchedule::fromInput($body['schedule']);
                if (empty($sv['ok'])) json_out(['ok' => false, 'error' => $sv['error'], 'field' => $sv['field'] ?? ''], 422);
                $schedTo = CourseSchedule::times($sv['fields']);
                if ($schedTo !== $schedFrom) {
                    if ($role === 'editor') $notice = trim(($notice ?? '') . ' Saved, but the dates were not changed: only an Academy admin sets them.');
                    else $fields += $sv['fields'];
                }
            }
            $slug = $ac->save($fields);
            if ($schedTo !== null && $schedTo !== $schedFrom && $role !== 'editor') {
                $schedDiff = [];
                foreach (CourseSchedule::FIELDS as $sf) {
                    if ($schedFrom[$sf] !== $schedTo[$sf]) $schedDiff[$sf] = [CourseSchedule::when($schedFrom[$sf]) ?: 'none', CourseSchedule::when($schedTo[$sf]) ?: 'none'];
                }
                AdminAudit::log('academy', 'course_dates', $slug, 'Changed the dates of the course ' . $t, null, null, $schedDiff);
            }
            CourseRules::forget();
            if (array_key_exists('pass_mark', $body) && $role !== 'editor' && ($saved = $ac->bySlug($slug, true))) {
                $pm = Grading::setPassMark((int) $saved['id'], $body['pass_mark'], CourseTeam::STUDIO);
                if (empty($pm['ok'])) $notice = trim(($notice ?? '') . ' Saved, but the pass mark was not changed: ' . ($pm['error'] ?? ''));
            }
            Sitemap::rebuild();
            json_out(['ok' => true, 'slug' => $slug, 'url' => rtrim(SITE_URL, '/') . '/academy/' . $slug . '/', 'notice' => $notice]);
        /* ── Teaching teams (lib/CourseTeam). The Studio acts as CourseTeam::STUDIO:
              require_admin() above has already authorised the session. ── */
        case 'ac_team': {
            $tc = $ac->bySlug(preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($_GET['slug'] ?? ''))), true);
            if (!$tc) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            json_out(['ok' => true] + $teamState((int) $tc['id']));
        }
        case 'ac_team_add':
        case 'ac_team_role':
        case 'ac_team_remove':
        case 'ac_team_invite_resend':
        case 'ac_team_invite_revoke': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $tc = $ac->bySlug(preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['slug'] ?? ''))), true);
            if (!$tc) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            $tcid = (int) $tc['id'];
            if ($action === 'ac_team_add' || $action === 'ac_team_invite_resend') {
                // Each one can send an email: limit them per signed-in admin.
                if (!av_rate_ok_for('ac_team_invite', AdminRoles::email() ?: 'studio', 30, 3600)) json_out(['ok' => false, 'error' => 'Too many invitations in the last hour. Try again later.'], 429);
            }
            if ($action === 'ac_team_add') {
                // No account yet → a pending invitation, emailed (lib/CourseInvites).
                $role = (string) ($body['role'] ?? '');
                if ($role === '') $role = CourseTeam::defaultRole($tcid);
                $tr = CourseInvites::addByEmail($tcid, (string) ($body['email'] ?? ''), $role, CourseTeam::STUDIO);
            } elseif ($action === 'ac_team_role') {
                $tr = CourseTeam::add($tcid, (int) ($body['user_id'] ?? 0), (string) ($body['role'] ?? ''), CourseTeam::STUDIO);
            } elseif ($action === 'ac_team_remove') {
                $tr = CourseTeam::remove($tcid, (int) ($body['user_id'] ?? 0), CourseTeam::STUDIO);
            } else {
                $inv = CourseInvites::get((int) ($body['invite_id'] ?? 0));
                if (!$inv || (int) $inv['course_id'] !== $tcid) json_out(['ok' => false, 'error' => 'That invitation is not on this course.'], 404);
                $tr = $action === 'ac_team_invite_resend' ? CourseInvites::resend((int) $inv['id'], CourseTeam::STUDIO) : CourseInvites::revoke((int) $inv['id'], CourseTeam::STUDIO);
            }
            if (empty($tr['ok'])) json_out(['ok' => false, 'error' => (string) ($tr['error'] ?? 'Not changed.'), 'code' => (string) ($tr['code'] ?? '')] + $teamState($tcid), 422);
            json_out(['ok' => true, 'message' => (string) ($tr['message'] ?? '')] + $teamState($tcid));
        }
        case 'ac_grants': {
            // List members explicitly granted access to a restricted course.
            $gslug = preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($_GET['slug'] ?? $body['slug'] ?? '')));
            $gc = $gslug ? $ac->bySlug($gslug, true) : null;
            if (!$gc) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            json_out(['ok' => true, 'grants' => $lms->courseAccessList((int) $gc['id'])]);
        }
        case 'ac_grant': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $gslug = preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['slug'] ?? '')));
            $gc = $gslug ? $ac->bySlug($gslug, true) : null;
            if (!$gc) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            $gu = $lms->userByEmail((string) ($body['email'] ?? ''));
            if (!$gu) json_out(['ok' => false, 'error' => 'No account exists for that email yet — ask them to sign in once, then grant access.'], 404);
            $lms->grantCourseAccess((int) $gc['id'], (int) $gu['id'], 0);
            json_out(['ok' => true, 'grants' => $lms->courseAccessList((int) $gc['id'])]);
        }
        case 'ac_revoke': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $gslug = preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['slug'] ?? '')));
            $gc = $gslug ? $ac->bySlug($gslug, true) : null;
            if (!$gc) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            $lms->revokeCourseAccess((int) $gc['id'], (int) ($body['user_id'] ?? 0));
            json_out(['ok' => true, 'grants' => $lms->courseAccessList((int) $gc['id'])]);
        }
        case 'ac_delete': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $dslug = preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['slug'] ?? '')));
            $dc = $ac->bySlug($dslug, true);
            if (!$dc) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            $usage = $lms->courseUsage((int) $dc['id']);
            // Deleting hard-cascades away enrolments + certificates — refuse unless forced.
            if (($usage['enrolments'] || $usage['certificates']) && empty($body['force'])) {
                json_out(['ok' => false, 'needs_confirm' => true, 'usage' => $usage,
                    'error' => 'This course has ' . $usage['enrolments'] . ' enrolment(s) and ' . $usage['certificates'] . ' certificate(s) that would be permanently destroyed. Archive it instead, or re-confirm to force-delete.'], 409);
            }
            $okd = $ac->delete($dslug);
            if ($okd) Sitemap::rebuild();
            json_out(['ok' => (bool) $okd]);
        }
        case 'ac_duplicate': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $ns = $ac->duplicate(preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['slug'] ?? ''))));
            if (!$ns) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            Sitemap::rebuild();
            json_out(['ok' => true, 'slug' => $ns]);
        }
        case 'ac_status': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $sslug = preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['slug'] ?? '')));
            $sc = $ac->bySlug($sslug, true);
            if ($sc && ($body['status'] ?? '') === 'published' && ($sc['status'] ?? '') !== 'published' && ($blk = CourseRules::publishBlockers($sc)))
                json_out(['ok' => false, 'code' => 'small_bank', 'blockers' => $blk, 'error' => CourseRules::blockerSentence($blk)], 409);
            $ok = $ac->setStatus($sslug, (string) ($body['status'] ?? 'draft'));
            if ($ok) Sitemap::rebuild();
            json_out(['ok' => (bool) $ok]);
        }

        /* ── Curriculum authoring (modules + lessons) ── */
        case 'ac_curriculum':
            $cs = $ac->bySlug(preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($_GET['slug'] ?? ''))), true);
            if (!$cs) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            json_out(['ok' => true, 'course' => ['slug' => $cs['slug'], 'title' => $cs['title']], 'modules' => $lms->curriculum((int) $cs['id'])]);
        case 'mod_save':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $title = trim((string) ($body['title'] ?? '')); if ($title === '') json_out(['ok' => false, 'error' => 'Title required.'], 422);
            if (!empty($body['id'])) { $mid = (int) $body['id']; $lms->renameModule($mid, $title); }
            else {
                $cs = $ac->bySlug(preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['course'] ?? ''))), true);
                if (!$cs) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
                $mid = $lms->addModule((int) $cs['id'], $title);
            }
            if (array_key_exists('summary', $body) || array_key_exists('objectives', $body))
                $lms->describeModule($mid, (string) ($body['summary'] ?? ''), (string) ($body['objectives'] ?? ''));
            json_out(['ok' => true, 'id' => $mid]);
        case 'mod_delete':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $lms->deleteModule((int) ($body['id'] ?? 0)); json_out(['ok' => true]);
        case 'lesson_get':
            $l = $lms->lessonById((int) ($_GET['id'] ?? 0));
            if (!$l) json_out(['ok' => false, 'error' => 'Not found.'], 404);
            json_out(['ok' => true, 'lesson' => $l]);
        case 'lesson_save':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            if (trim((string) ($body['title'] ?? '')) === '') json_out(['ok' => false, 'error' => 'A title is required.'], 422);
            $lbody = Embeds::sanitize(Embeds::embedify((string) ($body['body_html'] ?? '')));
            /* Validate + normalise the optional quiz with the SAME rule the player
               reads it by (LmsRepository::normaliseQuestion), so a question saved
               here can never mean something else on the learner's screen. */
            $kind = in_array($body['kind'] ?? '', ['assignment', 'discussion'], true) ? (string) $body['kind'] : '';
            $quizJson = null;
            if ($kind === '' && !empty($body['quiz']) && is_array($body['quiz']) && !empty($body['quiz']['questions'])) {
                $qs = [];
                foreach ((array) $body['quiz']['questions'] as $q) {
                    $n = is_array($q) ? LmsRepository::normaliseQuestion($q) : null;
                    if ($n) $qs[] = $n;
                }
                /* No per-quiz pass mark: a quiz is passed at the course's pass mark
                   (Grading::passMark via CourseRules). */
                if ($qs) $quizJson = json_encode([
                    'graded' => !array_key_exists('graded', $body['quiz']) || !empty($body['quiz']['graded']),
                    'attempts' => max(0, min(99, (int) ($body['quiz']['attempts'] ?? 0))),
                    'questions' => $qs,
                ], JSON_UNESCAPED_UNICODE);
            }
            $vurl = trim((string) ($body['video_url'] ?? ''));
            if ($vurl !== '' && Embeds::lessonVideo($vurl) === null)
                json_out(['ok' => false, 'error' => 'That video can’t be shown. Upload a video, or use a YouTube, Vimeo, Loom, Wistia or Google Drive link.'], 422);
            $capUrl = trim((string) ($body['captions_url'] ?? ''));
            if ($capUrl !== '' && Embeds::captionsFile($capUrl) === null)
                json_out(['ok' => false, 'error' => 'Captions must be a .vtt file.'], 422);
            /* Only what the editor sent: a field it does not send is kept (saveLesson). */
            $ld = ['id' => (int) ($body['id'] ?? 0), 'module_id' => (int) ($body['module_id'] ?? 0)];
            foreach (['slug', 'title', 'video_url', 'duration_min', 'is_preview', 'kind', 'weight', 'assignment_pass', 'transcript'] as $k)
                if (array_key_exists($k, $body)) $ld[$k] = is_string($body[$k]) ? trim($body[$k]) : $body[$k];
            if (array_key_exists('body_html', $body)) $ld['body_html'] = $lbody;
            if (array_key_exists('captions_url', $body)) $ld['captions_url'] = $capUrl;
            if (array_key_exists('resources', $body)) $ld['resources'] = is_array($body['resources']) ? $body['resources'] : [];
            if (array_key_exists('quiz', $body) || array_key_exists('kind', $body)) $ld['quiz_json'] = $quizJson;
            $id = $lms->saveLesson($ld);
            json_out(['ok' => true, 'id' => $id]);
        case 'ac_search': {
            /* Learners are people's names and emails: only roles that may see
               the roster (management and up) get them back. */
            $people = in_array(function_exists('av_admin_role') ? av_admin_role() : 'superadmin', ['admin', 'superadmin'], true);
            json_out(['ok' => true] + (new LmsCourseware(null, $lms))->search((string) ($_GET['q'] ?? ''), $people));
        }
        case 'ac_readiness': {
            $cs = $ac->bySlug(preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($_GET['slug'] ?? ''))), true);
            if (!$cs) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            json_out(['ok' => true, 'items' => (new LmsCourseware(null, $lms))->readiness($cs)]);
        }
        /* Accessibility across every course: the Studio's Accessibility screen.
           Same report as tools/academy-a11y-audit.php, for hosts with no shell. */
        case 'ac_a11y': {
            json_out(['ok' => true] + LessonA11y::audit(Database::pdo(), '', !empty($_GET['published'])));
        }
        case 'ac_a11y_csv': {
            $a = LessonA11y::audit(Database::pdo(), '', !empty($_GET['published']));
            $lms->audit('ac_a11y_csv', 'all courses', $a['fix'] . ' to fix, ' . $a['tip'] . ' tips');
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="academy-accessibility-' . date('Y-m-d') . '.csv"');
            $out = fopen('php://output', 'w');
            Csv::put($out, ['Course', 'Status', 'Lesson', 'Level', 'What to do']);
            foreach ($a['rows'] as $r) Csv::put($out, [$r['course_title'], $r['status'], $r['lesson_title'], $r['level'] === 'fix' ? 'Must fix' : 'Tip', $r['text']]);
            fclose($out); exit;
        }
        case 'outline_save': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $cs = $ac->bySlug(preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['course'] ?? ''))), true);
            if (!$cs) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            if (!$lms->saveOutline((int) $cs['id'], (array) ($body['modules'] ?? [])))
                json_out(['ok' => false, 'error' => 'The outline changed in another tab. Reload and try again.'], 409);
            json_out(['ok' => true, 'modules' => $lms->curriculum((int) $cs['id'])]);
        }
        case 'lesson_duplicate': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $nid = $lms->duplicateLesson((int) ($body['id'] ?? 0));
            json_out($nid ? ['ok' => true, 'id' => $nid] : ['ok' => false, 'error' => 'Not found.'], $nid ? 200 : 404);
        }
        case 'lesson_delete':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $lms->deleteLesson((int) ($body['id'] ?? 0)); json_out(['ok' => true]);

        /* ── Programmes (series of courses) ── */
        case 'prog_list':
            json_out(['ok' => true, 'programmes' => (new LmsCourseware(null, $lms))->programmes(false)]);
        case 'prog_get': {
            $pcw = new LmsCourseware(null, $lms);
            $pg = $pcw->programme(preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($_GET['slug'] ?? ''))), true);
            if (!$pg) json_out(['ok' => false, 'error' => 'Not found.'], 404);
            json_out(['ok' => true, 'programme' => $pg, 'courses' => array_map(static fn($c) => ['slug' => $c['slug'], 'title' => $c['title']], $pcw->programmeCourses((int) $pg['id'], true))]);
        }
        case 'prog_save': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            if (trim((string) ($body['title'] ?? '')) === '') json_out(['ok' => false, 'error' => 'A title is required.'], 422);
            $pslug = (new LmsCourseware(null, $lms))->saveProgramme([
                '_editing' => preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['editing'] ?? ''))),
                'title' => (string) $body['title'], 'slug' => (string) ($body['slug'] ?? ''), 'summary' => (string) ($body['summary'] ?? ''),
                'body_html' => Embeds::sanitize(Embeds::embedify((string) ($body['body_html'] ?? ''))),
                'cover_url' => av_safe_asset_url((string) ($body['cover_url'] ?? '')),
                'status' => (string) ($body['status'] ?? 'draft'), 'sort' => (int) ($body['sort'] ?? 0),
            ], array_values(array_filter(array_map(static fn($x) => preg_replace('/[^a-z0-9\-]/', '', strtolower((string) $x)), (array) ($body['courses'] ?? [])))));
            $lms->audit('prog_save', $pslug, 'programme');
            json_out(['ok' => true, 'slug' => $pslug]);
        }
        case 'prog_delete': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            $pslug = preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['slug'] ?? '')));
            $r = (new LmsCourseware(null, $lms))->deleteProgramme($pslug, !empty($body['force']));
            if (!empty($r['ok'])) $lms->audit('prog_delete', $pslug, 'programme');
            json_out($r, !empty($r['ok']) ? 200 : (!empty($r['needs_confirm']) ? 409 : 404));
        }

        default:
            json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
    }
} catch (Throwable $ex) {
    error_log('[admin api] ' . $ex->getMessage());
    json_out(['ok' => false, 'error' => av_is_prod() ? 'Server error.' : ('Server error: ' . $ex->getMessage())], 500);
}
