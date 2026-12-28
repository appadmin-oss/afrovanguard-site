<?php
/**
 * tests/drift.test.php — surviving a database that missed a migration.
 *
 * The bug class, stated once: a repository names a fixed list of columns, some of
 * which are added by one of `Database`'s **version-stamped** migration steps. A
 * deployment whose `schema_state` already matched never runs those steps, so the
 * columns are never added, and then every query naming one returns a 500. It is
 * not a subtle degradation — the Studio page is empty and the public page is down.
 *
 * This bit the Academy (`courses.access_type`) and the Diary (`articles.cover_url`)
 * independently. The distinction that matters: columns added by a subsystem's own
 * on-demand `ensure()` — Mentorship, Meetings, IQ — are re-checked on every call
 * and so heal themselves already. Only the stamped steps can leave a gap.
 *
 * Each table is dropped down to its pre-migration shape and then exercised, so
 * these assertions fail if anyone reintroduces an unguarded fixed column list.
 *
 * Run via tests/run.php (provides ck() and reset_users()).
 */
declare(strict_types=1);

$db = Database::pdo();

/** Drop $cols from $table, reporting how many actually went. */
$drift = function (string $table, array $cols) use ($db): int {
    $n = 0;
    foreach ($cols as $c) {
        try { $db->exec("ALTER TABLE $table DROP COLUMN $c"); $n++; } catch (Throwable $e) {}
    }
    return $n;
};

/* ══ articles — the Diary, admin and public ══════════════════════════════ */

// Exactly what Database::ensureColumns() adds, i.e. what a settled deployment
// created before those columns existed will be missing.
$articleLate = ['cover_url', 'og_image', 'audio_url', 'format', 'series_id', 'series_part', 'cover_is_dark'];
ck('drift: articles fixture dropped its late columns', $drift('articles', $articleLate) === count($articleLate));
ck('drift: articles.cover_url really is absent', !Database::columnExists('articles', 'cover_url'));

$repo = new DiaryRepository();
$threw = '';
$cards = null;
try { $cards = $repo->all(); } catch (Throwable $e) { $threw = $e->getMessage(); }
ck('drift: the public Diary listing does not throw', $threw === '');
ck('drift: it still returns rows', is_array($cards));
ck('drift: the articles schema healed itself', Database::columnExists('articles', 'cover_url'));

$threw2 = '';
try { $repo->allForAdmin(); } catch (Throwable $e) { $threw2 = $e->getMessage(); }
ck('drift: the Studio entry list does not throw', $threw2 === '');

// Writing must not name a column that is missing either.
$drift('articles', $articleLate);
$fresh = new DiaryRepository();
$threw3 = ''; $slug = '';
try {
    $slug = $fresh->save([
        'slug' => 'drift-entry', 'title' => 'Drift entry', 'dek' => 'd', 'category' => 'Dispatch',
        'authors_html' => 'The Afrovanguard Team', 'published' => 'Aug 18, 2026', 'published_at' => '2026-08-18',
        'read_minutes' => 3, 'gradient' => 'g-gold', 'mc_title' => 'X', 'cover_url' => '', 'og_image' => '',
        'body_html' => '<p>b</p>', 'audio_url' => '', 'featured' => false, 'status' => 'published',
        'format' => 'standard', 'series' => '', 'series_part' => 0, 'sections' => [], 'related' => [],
    ]);
} catch (Throwable $e) { $threw3 = $e->getMessage(); }
ck('drift: an entry saves against a drifted articles table', $threw3 === '' && $slug === 'drift-entry');
ck('drift: and the saved entry reads back', ($repo->bySlug('drift-entry', true)['title'] ?? '') === 'Drift entry');

/* ══ courses — the Academy ═══════════════════════════════════════════════ */

$courseLate = ['access_type', 'price_ngn', 'instructor_id', 'pass_code', 'cover_is_dark'];
ck('drift: courses fixture dropped its late columns', $drift('courses', $courseLate) === count($courseLate));

$ac = new AcademyRepository();
$threw4 = '';
try { $ac->all(); $ac->allForAdmin(); } catch (Throwable $e) { $threw4 = $e->getMessage(); }
ck('drift: the Academy catalogue and admin list do not throw', $threw4 === '');
ck('drift: the courses schema healed itself', Database::columnExists('courses', 'access_type'));

/* ══ The migration step itself must work on every engine ═════════════════ */

// ensureColumns() used to probe with `PRAGMA table_info`, which is not SQL on
// MySQL or Postgres — so the step threw there and a server database never gained
// these columns at all, which is the deployment most likely to be drifted.
$src = (string) file_get_contents(AV_ROOT . '/lib/Database.php');
$step = (string) (preg_split('/private static function ensureColumns/', $src)[1] ?? '');
$step = substr($step, 0, (int) strpos($step, "\n    }"));
// Comments are stripped first: the method's own comment explains what it used to
// do, and matching that would make this assertion pass for the wrong reason.
$code = (string) preg_replace('~^\s*//.*$~m', '', $step);
ck('drift: the articles migration no longer uses a SQLite-only PRAGMA',
   strpos($code, 'PRAGMA table_info') === false);
ck('drift: it probes portably instead', strpos($code, 'columnExists') !== false);
ck('drift: and it is driver-aware about column types', strpos($code, 'driver()') !== false);

// Both heals are reachable without a second copy of the DDL living elsewhere.
ck('drift: the articles heal is exposed', is_callable(['Database', 'ensureArticleSchema']));
ck('drift: the academy heal is exposed', is_callable(['Database', 'ensureAcademySchema']));

// Guard the guard: SCHEMA_REV must be past 1, or settled deployments never
// re-run the additive steps and every fix above only helps fresh installs.
$rev = (new ReflectionClass('Database'))->getConstant('SCHEMA_REV');
ck('drift: SCHEMA_REV was bumped so settled deployments re-migrate', is_int($rev) && $rev >= 2);

/* ══ Why the Portal and NGV are not exposed ══════════════════════════════
   Their subsystems re-run their own schema step on every request, so a missing
   column is re-added rather than being a permanent gap. That is not a happy
   accident — it is the difference between them and the two that broke, and it
   holds only while no subsystem starts gating its schema work on a flag stored
   in the database. These assertions fail if one starts to.
   ═══════════════════════════════════════════════════════════════════════ */

// The only persisted migration gate in the codebase is Database's own
// `schema_state`. Every other key in app_meta is content or config: a rules
// version counter, an AI knowledge cache, the auth policy, NGV page copy, the
// super-admin seed fingerprint, birthday sends. None of them gate DDL.
//
// This is an allowlist rather than a pattern match, because the risky thing is a
// key nobody has thought about. A NEW persisted key fails this assertion, and
// whoever adds it has to confirm it is not gating a migration — which is the
// mistake that took out the Academy and the Diary.
$knownMetaKeys = [
    'schema_state', 'schema_migrated_at',        // Database's own migration stamp
    'brand_theme', 'auth_policy',                // config
    'av_rules_ver', 'ai_knowledge', 'ai_knowledge_ver',
    'ngv_content', 'ngv_content_prev',
    'superadmin_seed_fp', 'superadmin_initial_password',
    // Reviewed, November audit. `superadmin_initial_password_at` dates the sealed
    // one-time password so it expires. `schema_failed_at` records a failed schema
    // run for Health; it does NOT gate one (a failed run leaves schema_state alone,
    // so the next request retries). `lms_verify_backfill_upto` is a pending
    // backfill, not a version stamp: present means "finish marking these
    // accounts verified", and it is cleared when done. `mysql_fk_held` lists the
    // foreign keys left off because rows already break them, for a person.
    'superadmin_initial_password_at', 'schema_failed_at', 'lms_verify_backfill_upto', 'mysql_fk_held',
    'bday_sent', 'diary_ref_codes',
    // Accountability (§13/§14). Reviewed: neither gates a migration.
    // `accountability_from` is the cold-start watermark — escalations never look
    // at sessions before it, so a lost value re-stamps to today and under-reports
    // rather than escalating history at everyone. `accountability_last_run` is the
    // once-a-day guard; a lost value costs one extra sweep, which is idempotent.
    'accountability_from', 'accountability_last_run',
    // Chat bot (lib/ChatBot). Reviewed: a cache of Google's PUBLIC signing
    // certificates, TTL'd and refetched from Google's own endpoint. Losing it
    // costs one HTTPS request. It holds no secret and gates no migration —
    // and it is never trusted on its own: a key id absent from it is rejected
    // rather than assumed valid, so a stale cache fails closed.
    'chat_certs',
    // NGV fees (lib/NgvLedger). Reviewed: gates no migration. It holds the
    // ledger's on/off switch, the rollout guard (`accrueFrom`), the reminder
    // cadence and any pinned amount. Losing it fails SAFE in every direction —
    // `enabled` defaults to false, so nothing accrues and nothing is chased; the
    // amounts fall back to the ones on the public page. The one field worth
    // naming is `accrueFrom`: lost, it re-stamps to the month fees are next
    // switched on, which under-charges rather than back-charging a roster.
    'ngv_fees',
    'ngv_fine_catalogue',   // NgvFines: the usual amount for each fine reason
    'ngv_fine_aliases',     // NgvFines: who a name, email or phone on a fines sheet meant, as a person chose it
    'av_dues_settings',     // Membership: dues prices, the day dues began, and the level they are owed from
    // NGV accrual's place in the roster (NgvLedger::accrueAll). Reviewed: gates
    // no migration. Lost, the next run starts at the first participant again —
    // accrual is idempotent per (member, kind, period), so it charges nothing
    // twice; it only redoes work.
    'ngv_accrue_cursor',
    // CACENTRE gate absences (lib/GateAttendance). Reviewed: gates no migration.
    // It is how far the absence sweep has gone. Lost, the sweep restarts at
    // yesterday — it never back-marks history, so it under-marks rather than
    // fining a roster for days nobody was watching.
    'gate_absent_swept_through',
    // NGG sessions (lib/NggVolunteers::syncSessions). Reviewed: gates no
    // migration. How far the session feed has been read. Lost, the next sync
    // reads every session again — each is credited once by its ref, so it
    // redoes work and double-counts nothing.
    'ngg_sessions_cursor',
    // Google Meet events (lib/MeetEvents). Reviewed: neither gates a migration.
    // `meet_events_sub` is the Workspace Events subscription and when it was
    // renewed — lost, the cron subscribes again. `google_oidc_jwks` is a cache
    // of Google's PUBLIC signing keys for push tokens, refetched every six
    // hours; it holds no secret, and a token signed by a key not in it fails.
    'meet_events_sub', 'google_oidc_jwks',
    // Older printed member cards (lib/MemberCards). Reviewed: gates no migration.
    // The shapes the gate decodes old cards by. Lost, those cards stop reading
    // at the gate until re-described; secure cards and NGV numbers are unaffected.
    'gate_card_formats',
    // Members' birthday emails (lib/Birthdays). Reviewed: gates no migration.
    // Who has had today's letter. Lost, somebody may get today's twice.
    'member_bday_sent',
    // The Studio's content store (lib/Cms). Reviewed: gates no migration. Marks
    // that the first editor's app_meta drafts were brought into cms_docs once.
    // Lost, the import runs again and finds nothing new to bring (it only
    // fills a draft or a first version that is not already there).
    'cms_legacy_imported',
    // The centres directory (lib/Centres). Reviewed: gates no migration. Marks
    // that the centres already typed on members were taken into av_centres
    // once. Lost, the adoption runs again and adds only names not yet listed.
    'av_centres_adopted',
    // Google (lib/GoogleAuth, lib/GoogleWorkspace). Reviewed: gate no migration.
    // The last failed Google round-trip and the last directory sync, shown on
    // the System page. Lost, the page says "none recorded" / "not run yet" and
    // the directory sync runs once more today (it is an idempotent upsert).
    'google_last_failure',
    // The last time Google answered a service-account call (lib/GoogleWorkspace,
    // hourly at most). Reviewed: gates no migration. Lost, a failure recorded
    // before it reads as current until the next success, an hour at most.
    'google_last_ok',
    'gws_directory_sync',
    // The person directory push (lib/DirectoryPush). Reviewed: gates no migration.
    // How far the roster sweep has walked lms_users. Lost, it starts again at
    // the top: every row is re-sent and upserts on its source key over there,
    // so the cost is one extra sweep's traffic and nothing else. It is a
    // position, never a record of what was sent — losing it cannot lose an
    // account, which is why a cursor was the right shape and a watermark of
    // "what changed" was not.
    'dir_push_cursor',
    // CACENTRE's goals (lib/CacGoals). Reviewed: gates no migration. When the
    // goals were last read, and what that run did (shown for support). Lost,
    // the next cron tick reads them again: mirrors upsert on cac_goal_id, so
    // nothing doubles.
    'cac_goals_synced_at', 'cac_goals_last', 'cac_goals_ver', 'cac_bridge_last',
    // The daily task report (lib/TaskReport). Reviewed: gates no migration.
    // The day it last went out; lost, that day's report is sent once more.
    'task_report_day',
    // Programme sessions (lib/ProgrammeSessions). Reviewed: gates no migration.
    // The last calendar CACENTRE sent; lost, it is fetched again.
    'programme_sessions_cache',
    // The resumable SQLite→server migration (lib/DbMigrateJob). Reviewed:
    // gates no migration of its own — it IS the migration's progress, the
    // table list and the per-table cursor, so a run survives the request
    // timeout that a shared host imposes. Holds NO credentials: the target
    // password is re-sent with each slice and never written down. Lost
    // mid-run, the copy so far stays in the target and the next attempt
    // needs "replace what is there", which empties it and starts over —
    // slower, never wrong.
    'db_migrate_job',
    // The Quest's two once-a-day sweeps (QuestLadder, QuestMoney): the day
    // each last ran, so a five-minute cron sweeps once. Losing one runs the
    // sweep again that day, and both are idempotent by source key.
    'quest_ladder_sweep_day',
    'quest_money_sweep_day',
    // VanQuest's community numbers, cached ten minutes. Reviewed: content, gates no migration.
    'vq_metrics',
    // When the daily backup last ran (lib/Backups). Reviewed: gates no
    // migration. Lost, the next cron tick takes one more backup that day.
    'backup_last',
    // The donations ledger's one-off carry-over from the display file
    // (Donations::ledgerBackfill). Reviewed: gates no migration of its own —
    // the ledger's rows are keyed by reference and inserted with INSERT
    // IGNORE, so losing the flag only re-reads the file once, adding nothing.
    'donations_ledger_backfilled',
    // Audit L5: when the daily Paystack sweep last ran and what it found
    // (Reconcile::sweep), and the cron's once-a-day gate for it. Reviewed:
    // gate no migration. Lost, the sweep runs once more; it adds nothing
    // already known, so it is idempotent.
    'reconcile_swept_at',
    'reconcile_swept',
    // Audit L7: the migration ladder's run lock (Migrations::up), a unix time
    // or ''. Reviewed: it guards migrations, it records none — what has run is
    // in schema_migrations. Lost mid-run, a second run could start; each
    // migration is IF NOT EXISTS and recorded only after it finishes.
    'migrations_lock',
    'engage_meta_checked',                       // EngageTemplates::dailyMetaCheck: the day Meta's template decisions were last read
    'circles_daily_run',                         // Circles::daily: the UTC day the site last formed circles and checked Leads (ADR 0141)
    'circles_generational_since', 'coi_register_loaded',                // Circles::daily: when the generational model first ran; missed sessions count from here
    // P93: when a Studio read last ran the ladder (Migrations::upIfDue), a unix
    // time. Reviewed: a throttle only. Lost, the next staff read runs up() once
    // more, which is a no-op when nothing is pending.
    'migrations_checked',
    // P96: when a web request may next run the NGV fee accrual while the cron is
    // down (NgvLedger::accrueIfDue), a unix time. Reviewed: a throttle only, gates
    // no migration. Lost, the next staff or portal read runs one accrual pass,
    // which posts nothing twice (postCharge is idempotent).
    'ngv_accrue_web_next',
    // Audit L7: when the cron last ticked (CronHeartbeat), a unix time.
    // Reviewed: gates no migration. Lost, health.php says "never" until the
    // next tick five minutes later, and no gap is reported for that one.
    'cron_last_tick',
    // Batch M1: the day both affirmation publishers were last warned
    // (Engage::warnPublishers), Y-m-d. Reviewed: gates no migration. Lost, they
    // are warned once more that day.
    'engage_warned_on',
    // Batch P17: the last Love Exchange feed read from Africa GATES (LoveExchangeFeed,
    // ADR 0033), JSON {site, at, body}. Reviewed: gates no migration. Lost, the
    // feed is read again at the next digest build.
    'lovex_feed',
    // Batch P18: the last day MemberBreak::tick ran (ADR 0034), Y-m-d. Reviewed:
    // gates no migration. Lost, it runs again that day; every step in it is once only.
    'member_break_day',
    // Batch M1: the first joining day the welcome series applies to
    // (Engage::cronTick), Y-m-d, set once. Reviewed: gates no migration. Lost,
    // it is set to the day it is next read, so members who joined before then
    // are skipped rather than sent a welcome late: it can only send less.
    'engage_onboarding_from',
    // Batch M2: corrections to moving holidays (EngageLibrary::setMoving), JSON
    // of key => year => [from, to]. Reviewed: gates no migration. Lost, the
    // built-in dates in lib/engage_messages.php are used again.
    'engage_moving_dates',
    // Batch M2: engage_pause_sms / engage_pause_whatsapp, the unix time a
    // provider's "too many requests" pause ends (EngageGuard::after). Reviewed:
    // gates no migration. Lost, sending resumes at once and the next 429 sets it again.
    'engage_pause_',
    // Batch M2: the Lagos day engagement levels were last recomputed
    // (Engage::cronTick), Y-m-d. Reviewed: gates no migration. Lost, they are
    // recomputed once more that day.
    'engage_levels_day',
    // Batch M2: the key that signs tracked links in messages (Engage::trackUrl),
    // made once. Reviewed: gates no migration. Lost, a new key is made and older
    // links open the portal without recording the click.
    'engage_link_key',
    // Batch T1: the last org account welcomed to Team Chat (CommunityMail::welcomeTick).
    // Reviewed: gates no migration. Lost, the next run only sets it again, so
    // nobody is welcomed twice and nobody already there is welcomed late.
    'community_welcomed_through',
    // Batch T1: the week whose chat digest went out (CommunityMail::digestTick),
    // claimed before sending. Reviewed: gates no migration. Lost on a Monday
    // after sending, that week's digest could go out once more.
    'community_digest_week',
    // Batch C7: the Academy courses each level requires before a promotion takes
    // effect (LeadershipPath::trainingMap), set by the committee. Reviewed: gates
    // no migration. Lost, no course is required until the committee sets them again.
    'leadership_training',
    // Batch P7: the IndexNow key (IndexNow::key), made once; the last profile
    // signatures sent to IndexNow (IndexNow::syncPeople); the day the People search
    // sweep last ran (PersonImpact::sweep). Reviewed: none gates a migration. Lost,
    // a new key is made and served at /indexnow.txt, every indexable profile is sent
    // once more, and the sweep runs again that day (its nudges are deduplicated).
    'indexnow_key', 'indexnow_people', 'people_search_day',
    // ADR 0128: the day the next-step reminders last ran (Nudges::journeySteps).
    // Reviewed: gates no migration. Lost, they run again that day, and each
    // reminder is sent once anyway (Notifications refuses a key it has seen).
    'nudge_journey_day',
    // ADR 0129: engage_pause_email, the unix time the mail server's refusal pause ends
    // (EngageGuard::after on an SMTP lockout). Reviewed: gates no migration. Lost, email
    // resumes at once and the next refusal sets it again.
    'engage_pause_email',
];
$foundKeys = [];
foreach (glob(AV_ROOT . '/lib/*.php') as $f) {
    $src = (string) file_get_contents($f);
    // Literal keys, plus the constants those files use for them.
    if (preg_match_all("~meta(?:Get|Set)\('([a-z_]+)'~", $src, $m)) {
        foreach ($m[1] as $k) $foundKeys[$k] = true;
    }
    if (preg_match_all("~private const [A-Z_]+ = '([a-z_]+)';~", $src, $m2)) {
        // Only count constants in files that actually touch app_meta.
        if (strpos($src, 'metaGet') !== false || strpos($src, 'metaSet') !== false) {
            foreach ($m2[1] as $k) $foundKeys[$k] = true;
        }
    }
}
$unknown = array_values(array_diff(array_keys($foundKeys), $knownMetaKeys));
ck('drift: no unreviewed persisted meta key has appeared', $unknown === []);
if ($unknown !== []) error_log('[test] unreviewed app_meta keys: ' . implode(', ', $unknown));

// NGV runs on its own database and its own provisioning, so it needs its own
// check. provision() must stay unstamped — guarded per process, never persisted —
// because its participants INSERT names `plan` in a fixed column list, so a
// database that missed that ALTER would fail every enrolment.
$ngvSrc = (string) @file_get_contents(AV_ROOT . '/lib/NgvDb.php');
ck('drift: NgvDb provisions on connect', strpos($ngvSrc, 'self::provision();') !== false);
ck('drift: and does not persist a migration stamp',
   strpos($ngvSrc, 'metaSet') === false && strpos($ngvSrc, 'schema_state') === false);
// Repair is now the whole-schema additive sync rather than one hand-written ALTER
// for one column. The behaviour is proved live below; this pins the wiring, and
// that the DDL stays the single source both the create and the sync read.
ck('drift: NgvDb runs the additive schema sync',
   strpos($ngvSrc, 'syncTablesFromDdl') !== false);
ck('drift: and the sync reads the same DDL provisioning uses',
   strpos($ngvSrc, '$ddl = self::ddl();') !== false);
ck('drift: no hand-written per-column ALTER is left to fall out of date',
   strpos($ngvSrc, 'ALTER TABLE ngv_participants ADD COLUMN') === false);
/* The DDL is a NOWDOC. It was a double-quoted string, and that cost three
   separate breakages: a double quote anywhere in the SQL or its comments ended
   the string, and a `$` interpolated — both things you write without thinking in
   prose about a schema. The remaining trap is the semicolon, because execSchema
   splits statements by exploding on it, so that one is asserted directly. */
ck('drift: the NGV DDL is a nowdoc, so a quote or a $ in it cannot break the schema',
   strpos($ngvSrc, "return <<<'SQL'") !== false);
ck('drift: and no comment inside it contains a semicolon, which would cut a CREATE in half',
   (function () use ($ngvSrc): bool {
       if (!preg_match("~return <<<'SQL'\n(.*?)\nSQL;~s", $ngvSrc, $m)) return false;
       foreach (explode("\n", $m[1]) as $line) {
           $t = ltrim($line);
           if ((strncmp($t, '/*', 2) === 0 || strncmp($t, '*', 1) === 0 || strncmp($t, '--', 2) === 0)
               && strpos($t, ';') !== false) return false;
       }
       return true;
   })());

// Live proof rather than a source grep: drop the column, reconnect, expect it back.
if (class_exists('NgvDb')) {
    try {
        $npdo = NgvDb::pdo();
        $has = function () use ($npdo): bool {
            foreach ($npdo->query('PRAGMA table_info(ngv_participants)') as $r) {
                if (($r['name'] ?? '') === 'plan') return true;
            }
            return false;
        };
        ck('drift: ngv_participants.plan starts present', $has());
        $npdo->exec('ALTER TABLE ngv_participants DROP COLUMN plan');
        ck('drift: the NGV fixture dropped it', !$has());
        // provision() is per-process, so clear the flag to simulate a fresh request.
        $flag = new ReflectionProperty('NgvDb', 'provisioned');
        $flag->setAccessible(true); $flag->setValue(null, false);
        $m = new ReflectionMethod('NgvDb', 'provision'); $m->setAccessible(true); $m->invoke(null);
        ck('drift: a fresh request repairs it', $has());
    } catch (Throwable $e) {
        ck('drift: the NGV heal check ran', false);
        error_log('[test] ngv heal: ' . $e->getMessage());
    }
}

/* ══ The additive sync itself ════════════════════════════════════════════
   `CREATE TABLE IF NOT EXISTS` cannot deliver a column added to the DDL later, so
   a deployed database silently never gets it. `Database::syncTablesFromDdl()` is
   the general repair, and NGV depends on it more than the main database does: it
   has no schema.<driver>.sql and no out-of-band migrate script, so this is its
   only additive path.
   ═══════════════════════════════════════════════════════════════════════ */

if (class_exists('NgvDb')) {
    $npdo = NgvDb::pdo();
    $dm = new ReflectionMethod('NgvDb', 'ddl'); $dm->setAccessible(true);
    $ngvDdl = (string) $dm->invoke(null);
    $colsOf = function (string $t) use ($npdo): array {
        $out = [];
        foreach ($npdo->query('PRAGMA table_info(' . $t . ')') as $r) $out[] = (string) ($r['name'] ?? '');
        return $out;
    };

    // Every NGV table, not just the one that had a hand-written ALTER. `plan` on
    // ngv_applications is the case that motivated this: it is named in a fixed
    // INSERT list and had no repair path at all.
    $ngvDrop = [
        'ngv_participants'   => ['plan', 'focus_note', 'books', 'remind_off', 'training_total', 'statement_at'],
        'ngv_applications'   => ['plan', 'education', 'reviewed_by'],
        // `credit_kind` is the one this repair path now genuinely carries: every
        // deployed NGV database has ngv_payments WITHOUT it, and the ledger reads
        // it to tell money received from money waived.
        'ngv_payments'       => ['voided', 'method', 'credit_kind', 'void_reason', 'receipt_at'],
        'ngv_charges'        => ['reason', 'source', 'void_reason'],
        // `entry_id` is the link between a damage record and the fine raised for
        // it. Lost, the record stops being able to point at the charge it made.
        'ngv_damages'        => ['assessed', 'charged', 'entry_id', 'notify', 'photos'],
        'ngv_certifications' => ['reference', 'issued_by', 'revoked_at', 'revoke_reason'],
    ];
    $droppedOk = true;
    foreach ($ngvDrop as $t => $cs) {
        foreach ($cs as $c) {
            try { $npdo->exec("ALTER TABLE $t DROP COLUMN $c"); } catch (Throwable $e) { $droppedOk = false; }
        }
    }
    ck('sync: the NGV fixture dropped columns from every table', $droppedOk);

    // A pre-ledger payment row: the repair has to leave it readable AND give it
    // the credit_kind the ledger's arithmetic reads, or every payment already
    // recorded stops counting as money received the day this ships.
    $npdo->exec("INSERT INTO ngv_payments (member_id, kind, amount) VALUES (4343, 'commitment', 750)");

    $addedN = Database::syncTablesFromDdl($npdo, $ngvDdl, 'sqlite', 'test');
    ck('sync: it reports how many columns it added', $addedN === 26);
    ck('sync: a payment row that predates credit_kind is repaired to a real payment',
       (string) $npdo->query('SELECT credit_kind FROM ngv_payments WHERE member_id = 4343')->fetchColumn() === 'payment');
    $allBack = true;
    foreach ($ngvDrop as $t => $cs) {
        $have = $colsOf($t);
        foreach ($cs as $c) if (!in_array($c, $have, true)) $allBack = false;
    }
    ck('sync: every dropped column is restored', $allBack);
    ck('sync: including ngv_applications.plan, which had no ALTER path',
       in_array('plan', $colsOf('ngv_applications'), true));

    // Running twice must be a no-op, or every request would churn the schema.
    ck('sync: it is idempotent', Database::syncTablesFromDdl($npdo, $ngvDdl, 'sqlite', 'test') === 0);

    // A missing table is created outright, not merely diffed.
    $npdo->exec('DROP TABLE IF EXISTS ngv_certifications');
    Database::syncTablesFromDdl($npdo, $ngvDdl, 'sqlite', 'test');
    ck('sync: a missing table is recreated', $colsOf('ngv_certifications') !== []);

    // Data already in the table must survive the repair — this runs against
    // populated tables in production, which is why the softening below exists.
    $npdo->exec("INSERT INTO ngv_payments (member_id, amount) VALUES (4242, 500)");
    $npdo->exec("ALTER TABLE ngv_payments DROP COLUMN note");
    Database::syncTablesFromDdl($npdo, $ngvDdl, 'sqlite', 'test');
    ck('sync: existing rows survive a repair',
       (int) $npdo->query('SELECT amount FROM ngv_payments WHERE member_id = 4242')->fetchColumn() === 500);
    ck('sync: and the column came back on the populated table',
       in_array('note', $colsOf('ngv_payments'), true));
}

// Softening: a column that cannot be added verbatim must still land. NOT NULL with
// no default and a non-constant DEFAULT both have to be relaxed, because ADD COLUMN
// refuses them on a populated table — and a nullable column beats an aborted
// migration and a 500 on every query that names it.
// A dedicated in-memory connection: the worker takes any PDO by design, and this
// keeps the DDL clear of read locks held by other statements in the suite.
$soft = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
try {
    $soft->exec('DROP TABLE IF EXISTS t_sync_soft');
    $soft->exec("CREATE TABLE t_sync_soft (id INTEGER PRIMARY KEY AUTOINCREMENT, a TEXT NOT NULL DEFAULT '')");
    $soft->exec("INSERT INTO t_sync_soft (a) VALUES ('existing row')");
    $softDdl = "CREATE TABLE IF NOT EXISTS t_sync_soft (id INTEGER PRIMARY KEY AUTOINCREMENT, "
             . "a TEXT NOT NULL DEFAULT '', b TEXT NOT NULL, c TEXT NOT NULL DEFAULT (datetime('now')), d INTEGER NOT NULL DEFAULT 7);";
    $n = Database::syncTablesFromDdl($soft, $softDdl, 'sqlite', 'test');
    $have = [];
    foreach ($soft->query('PRAGMA table_info(t_sync_soft)') as $r) $have[] = (string) $r['name'];
    ck('sync: NOT NULL without a default is softened and still added', in_array('b', $have, true));
    ck('sync: a non-constant DEFAULT is softened and still added', in_array('c', $have, true));
    ck('sync: a constant DEFAULT is preserved', in_array('d', $have, true));
    ck('sync: the existing row is untouched',
       (string) $soft->query("SELECT a FROM t_sync_soft WHERE id = 1")->fetchColumn() === 'existing row');
    ck('sync: and it reports the three additions', $n === 3);
    // PRIMARY KEY / AUTOINCREMENT columns are never added — SQLite cannot, and the
    // table already has its key anyway.
    ck('sync: it does not try to add a primary key', !in_array('id2', $have, true));
    $soft->exec('DROP TABLE IF EXISTS t_sync_soft');
} catch (Throwable $e) {
    ck('sync: the softening check ran', false);
    error_log('[test] softening: ' . $e->getMessage());
}

// One source of truth: syncSchemaFromFile() must delegate rather than keep a
// second copy of the parser that can drift from this one.
$dbSrc = (string) file_get_contents(AV_ROOT . '/lib/Database.php');
$fromFile = (string) (preg_split('/private static function syncSchemaFromFile/', $dbSrc)[1] ?? '');
$fromFile = substr($fromFile, 0, (int) strpos($fromFile, "\n    }"));
ck('sync: the main schema sync delegates to the shared worker',
   strpos($fromFile, 'syncTablesFromDdl') !== false);
ck('sync: and keeps no parser of its own', strpos($fromFile, 'PRAGMA table_info') === false);

try { $db->exec("DELETE FROM articles WHERE slug = 'drift-entry'"); } catch (Throwable $e) {}
