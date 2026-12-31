<?php
/**
 * lib/bootstrap.php — single entry point for the Diary backend.
 *
 * Loads shared config + the modular data layer. Include this from any
 * diary endpoint (index.php, article.php, api.php). Everything the Diary
 * needs flows from here, so the pieces stay connected and in sync.
 */
declare(strict_types=1);

if (!defined('AV_ROOT')) define('AV_ROOT', dirname(__DIR__));

// Composer's autoloader, once and early — PHPMailer for mail, CommonMark for
// Chioma's replies. Guarded: this tree is deployed by git, and a vendor/ that
// was never installed must degrade to the no-library paths, not fatal here.
// No technical text ever reaches a visitor, and the PHP floor (README: 8.1+) is checked
// before any library loads: both in lib/quiet.php (ADR 0067). Composer's own platform
// check is off ("platform-check": false) because it prints its finding as raw text.
require_once __DIR__ . '/quiet.php';
if (is_file(AV_ROOT . '/vendor/autoload.php')) require_once AV_ROOT . '/vendor/autoload.php';

// ── .env loader ─────────────────────────────────────────────────────────────
// Shared cPanel hosting has no Composer/dotenv, and a `.env` file is otherwise
// just inert text — PHP never reads it, so every getenv() below returns false
// and the whole app behaves as "unconfigured" (no email, no admin, no AI…).
// Parse a .env file ourselves and populate the environment so getenv() sees it.
//
// Precedence: a variable ALREADY in the real environment (Apache SetEnv / PHP-FPM
// / system env) always wins and is never overwritten — the file only fills gaps.
// Location search (first readable wins): $AV_ENV_FILE, then one level ABOVE the
// web root (recommended — not web-served), then the app root. Keep `.env` out of
// the web root when you can; if it must live there, ensure the server denies it.
//
// Supported syntax (a pragmatic subset of the dotenv conventions):
//   • blank lines and `#` / `;` comment lines
//   • `export KEY=…` prefixes (space- or tab-separated)
//   • a leading UTF-8 BOM, and CRLF / CR / LF line endings
//   • single-quoted values  → fully literal (no escapes, no expansion)
//   • double-quoted values  → `\n \r \t \" \\` escapes + `${VAR}` expansion
//   • MULTI-LINE quoted values — a quote left open continues onto later lines
//     until its match, so a pasted service-account JSON or PEM key parses whole
//   • unquoted values        → trailing ` # comment` stripped, `${VAR}` expanded
//   • `${VAR}` resolves to the real environment, else an earlier line in this
//     file, else is left untouched (a literal `$` survives unless it begins
//     a well-formed `${NAME}`, so secrets containing `$` are never mangled).
(static function (): void {
    $candidates = [];
    $explicit = getenv('AV_ENV_FILE');
    if (is_string($explicit) && $explicit !== '') $candidates[] = $explicit;
    $candidates[] = dirname(AV_ROOT) . '/.env'; // above the web root (preferred)
    $candidates[] = AV_ROOT . '/.env';          // inside the app root (convenient)

    $file = null;
    foreach ($candidates as $c) {
        if (is_string($c) && $c !== '' && @is_file($c) && @is_readable($c) && (@filesize($c) ?: 0) <= 262144) { $file = $c; break; }
    }
    if ($file === null) return;

    $raw = @file_get_contents($file);
    if (!is_string($raw) || $raw === '') return;

    // Drop a leading UTF-8 BOM (it would otherwise become part of the first key
    // name, so that variable would silently fail the key regex and be lost),
    // then normalise CRLF / CR to LF so line handling is uniform.
    if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) $raw = substr($raw, 3);
    $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $raw));
    $n     = count($lines);

    // Index of the next *unescaped* closing quote in $s (the content AFTER the
    // opening quote). Backslash escapes only count inside double quotes. -1 = none.
    $closeAt = static function (string $s, string $q): int {
        for ($i = 0, $len = strlen($s); $i < $len; $i++) {
            if ($q === '"' && $s[$i] === '\\') { $i++; continue; }
            if (($s[$i] ?? '') === $q) return $i;
        }
        return -1;
    };

    $loaded = [];   // values resolved so far, so later lines can reference them
    $expand = static function (string $s) use (&$loaded): string {
        return preg_replace_callback('/\$\{([A-Za-z_][A-Za-z0-9_]*)\}/', static function (array $m) use (&$loaded): string {
            $env = getenv($m[1]);
            if ($env !== false && $env !== '') return $env;   // real env wins
            return $loaded[$m[1]] ?? $m[0];                   // earlier var, else leave literal
        }, $s) ?? $s;
    };

    for ($i = 0; $i < $n; $i++) {
        $line = trim($lines[$i]);
        if ($line === '' || $line[0] === '#' || $line[0] === ';') continue; // blank / comment
        $line = preg_replace('/^export[ \t]+/', '', $line, 1) ?? $line;     // optional `export `

        $eq = strpos($line, '=');
        if ($eq === false) continue;
        $key = trim(substr($line, 0, $eq));
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) continue;      // ignore junk keys

        $rest  = ltrim(substr($line, $eq + 1));
        $quote = ($rest !== '' && ($rest[0] === '"' || $rest[0] === "'")) ? $rest[0] : '';

        if ($quote !== '') {
            // Quoted: take the content up to the matching closing quote, pulling
            // in further lines while the quote stays open (multi-line secrets).
            $body  = substr($rest, 1);
            $close = $closeAt($body, $quote);
            while ($close < 0 && $i + 1 < $n) {
                $body .= "\n" . $lines[++$i];
                $close = $closeAt($body, $quote);
            }
            $val = $close >= 0 ? substr($body, 0, $close) : $body; // unterminated ⇒ take the rest
            if ($quote === '"') {
                // strtr is single-pass, so an escaped backslash (`\\`) is not
                // re-interpreted — unlike a sequence of str_replace() calls.
                $val = strtr($val, ['\\\\' => '\\', '\\n' => "\n", '\\r' => "\r", '\\t' => "\t", '\\"' => '"']);
                $val = $expand($val);
            }
            // Single quotes are fully literal — no escapes, no expansion.
        } else {
            // Unquoted: strip a trailing inline comment introduced by whitespace +
            // '#' (so the heavily-commented .env.example works once values are
            // filled in), keep a '#' that's part of the value (e.g. p#ss), expand.
            $val = rtrim((string) preg_replace('/\s+#.*$/', '', $rest));
            $val = $expand($val);
        }

        // Real environment wins; the file only fills what isn't already set. We
        // still record the live value so later `${VAR}` references resolve to it.
        $cur = getenv($key);
        if ($cur !== false && $cur !== '') { $loaded[$key] = $cur; continue; }

        putenv("{$key}={$val}");
        $_ENV[$key]    = $val;
        $_SERVER[$key] = $val;
        $loaded[$key]  = $val;
    }
})();

// The database the Studio switched the site to (Database → Switch), unless
// the host's own settings already choose one. lib/DbSwitch.php.
require_once __DIR__ . '/DbSwitch.php';
DbSwitch::apply();

// Reuse the site's config.php if deployed; otherwise fall back to safe
// public defaults so the Diary runs standalone (and in local dev).
//
// This used to load config.php ONLY when all four of AV_SMTP_PASSWORD,
// AV_PAYSTACK_PK, AV_PAYSTACK_SK and AV_ADMIN_TOKEN were set, on the grounds
// that config.php "historically hard-exits" on a missing secret. It does not,
// and no version of config.example.php in this repository's history ever has:
// _av_require_env() logs the missing name and returns '' so that ONE feature
// goes quiet. The guard was therefore all cost and no protection, and the cost
// was severe and silent — a single unset Paystack key meant config.php was
// never read, so SMTP_HOST / SMTP_USERNAME / SMTP_PASSWORD / FROM_EMAIL were
// never defined, Mailer::configured() was false, the SMTP path was skipped
// entirely and EVERY email on the site fell through to PHP mail(), which shared
// hosts drop. A payments key could switch off the mail.
//
// So: load it, and let each feature miss its own secret. The one thing worth
// guarding against is a hand-edited config that really does exit — an exit
// during require cannot be caught, so it is detected in the source first.
$cfg = AV_ROOT . '/config.php';
$GLOBALS['__av_cfg'] = ['present' => false, 'loaded' => false, 'missing' => [], 'reason' => ''];
if (is_file($cfg)) {
    $GLOBALS['__av_cfg']['present'] = true;
    foreach (['AV_SMTP_PASSWORD', 'AV_PAYSTACK_PK', 'AV_PAYSTACK_SK', 'AV_ADMIN_TOKEN'] as $__k) {
        $__v = getenv($__k);
        if ($__v === false || $__v === '') $GLOBALS['__av_cfg']['missing'][] = $__k;
    }
    // A legacy config whose required-env helper terminates the request: only
    // that shape still needs every secret present before it is safe to load.
    $__src   = (string) @file_get_contents($cfg);
    $__fatal = (bool) preg_match('/function\s+_av_require_env\b.{0,400}?\b(?:exit|die)\s*\(/s', $__src);
    if (!$__fatal || !$GLOBALS['__av_cfg']['missing']) {
        require_once $cfg;
        $GLOBALS['__av_cfg']['loaded'] = true;
        if ($GLOBALS['__av_cfg']['missing']) {
            error_log('[AV bootstrap] config.php loaded; these secrets are unset, so only their own '
                . 'features are off: ' . implode(', ', $GLOBALS['__av_cfg']['missing']));
        }
    } else {
        $GLOBALS['__av_cfg']['reason'] = 'config.php exits when a secret is missing, and '
            . implode(', ', $GLOBALS['__av_cfg']['missing']) . ' '
            . (count($GLOBALS['__av_cfg']['missing']) === 1 ? 'is' : 'are') . ' unset';
        error_log('[AV bootstrap] ' . $GLOBALS['__av_cfg']['reason'] . ' — serving the public site '
            . 'from env fallbacks. Set them (e.g. via .htaccess SetEnv) to restore '
            . 'donation/contact/admin features, or update config.php to the current '
            . 'config.example.php, whose _av_require_env() disables one feature instead of the site.');
    }
}

/**
 * Whether the site's own config.php was read this request, and why not.
 * The email diagnostic needs this: "SMTP not configured" with an empty host
 * reads as "you never set credentials", when the truth may be "your
 * credentials are in a file that was never loaded".
 */
function av_config_state(): array
{
    return $GLOBALS['__av_cfg'] ?? ['present' => false, 'loaded' => false, 'missing' => [], 'reason' => ''];
}
if (!defined('SITE_URL'))         define('SITE_URL', 'https://afrovanguard.org.ng');
if (!defined('AV_DB_PATH'))       define('AV_DB_PATH', getenv('AV_DB_PATH') ?: (AV_ROOT . '/db/diary.sqlite'));
// Organisation timezone. Data is stored UTC; this is the wall-clock members
// live in (Nigeria = WAT, UTC+1, no DST). Per-user overrides via Prefs.
if (!defined('AV_TZ'))            define('AV_TZ', getenv('AV_TZ') ?: 'Africa/Lagos');
/* Stored timestamps are UTC, and so is everything that writes one. date() used
   whatever the host's php.ini said, SQLite's datetime('now') is UTC and MySQL's
   NOW() is the server's own zone, so one table could hold three clocks and a
   "last 24 hours" query compared across them. The wall clock people read is
   AV_TZ, applied when a time is shown (av_now_tz, av_today_tz). */
date_default_timezone_set('UTC');

// Admin token (config.php or AV_ADMIN_TOKEN env). Absent ⇒ admin disabled.
if (!defined('ADMIN_TOKEN')) {
    $t = getenv('AV_ADMIN_TOKEN');
    if ($t !== false && $t !== '') define('ADMIN_TOKEN', $t);
}
// Dedicated signing key for admin cookies + CSRF tokens (config.php or
// APP_KEY / AV_APP_KEY env). Keeping this separate from ADMIN_TOKEN lets the
// break-glass credential be rotated without logging every admin out. Absent ⇒
// av_secret() falls back to ADMIN_TOKEN (legacy single-secret behaviour).
if (!defined('APP_KEY')) {
    $k = getenv('APP_KEY') ?: getenv('AV_APP_KEY');
    if ($k !== false && $k !== '') define('APP_KEY', $k);
}
// Whether the scoped integrations API may share mentor EMAIL addresses with a
// trusted sister site (mentors.directory). Defaults to on for back-compat with
// the existing NextGenGen mirror; set AV_MENTORS_SHARE_EMAIL=0 to share only a
// stable cross-site `ref` (the mirror can dedupe on that) and omit the PII.
if (!defined('AV_MENTORS_SHARE_EMAIL')) {
    $v = getenv('AV_MENTORS_SHARE_EMAIL');
    define('AV_MENTORS_SHARE_EMAIL', $v === false || $v === '' ? true : !in_array(strtolower((string) $v), ['0', 'false', 'no', 'off'], true));
}
// Cloudinary (config.php or env). Absent ⇒ uploads fall back to local /uploads.
foreach (['CLOUDINARY_CLOUD_NAME', 'CLOUDINARY_API_KEY', 'CLOUDINARY_API_SECRET'] as $k) {
    if (!defined($k)) { $v = getenv($k); if ($v !== false && $v !== '') define($k, $v); }
}
// Payments (Paystack primary — already used by donations — + optional Flutterwave).
// config.php normally defines PAYSTACK_PUBLIC_KEY / PAYSTACK_SECRET_KEY directly;
// also accept the donation system's AV_PAYSTACK_PK/SK env aliases as a fallback.
if (!defined('PAYSTACK_PUBLIC_KEY')) { $v = getenv('PAYSTACK_PUBLIC_KEY') ?: getenv('AV_PAYSTACK_PK'); if ($v) define('PAYSTACK_PUBLIC_KEY', $v); }
if (!defined('PAYSTACK_SECRET_KEY')) { $v = getenv('PAYSTACK_SECRET_KEY') ?: getenv('AV_PAYSTACK_SK'); if ($v) define('PAYSTACK_SECRET_KEY', $v); }
foreach (['FLW_PUBLIC_KEY', 'FLW_SECRET_KEY'] as $k) {
    if (!defined($k)) { $v = getenv($k); if ($v !== false && $v !== '') define($k, $v); }
}
if (!defined('AV_MEMBERSHIP_NGN')) { $v = getenv('AV_MEMBERSHIP_NGN'); define('AV_MEMBERSHIP_NGN', $v !== false && $v !== '' ? (int) $v : 5000); }
// Academy membership is a donation (lib/AcademyDonation.php): from AV_MEMBERSHIP_MIN_USD dollars a
// year, charged in naira at AV_USD_NGN naira per dollar. AV_MEMBERSHIP_NGN above is no longer the
// price; it is kept so an old config file still loads.
if (!defined('AV_MEMBERSHIP_MIN_USD')) { $v = getenv('AV_MEMBERSHIP_MIN_USD'); define('AV_MEMBERSHIP_MIN_USD', $v !== false && $v !== '' ? (int) $v : 20); }
if (!defined('AV_USD_NGN')) { $v = getenv('AV_USD_NGN'); define('AV_USD_NGN', $v !== false && $v !== '' ? (int) $v : 1500); }
// Membership DUES (the "How Afrovanguard Works" framework contribution) — distinct
// from the Academy membership price above. Voluntary from Level A: ₦1,000/month
// or ₦12,000/year (mandatory from Level C).
if (!defined('AV_DUES_MONTHLY_NGN')) { $v = getenv('AV_DUES_MONTHLY_NGN'); define('AV_DUES_MONTHLY_NGN', $v !== false && $v !== '' ? (int) $v : 1000); }
if (!defined('AV_DUES_ANNUAL_NGN'))  { $v = getenv('AV_DUES_ANNUAL_NGN');  define('AV_DUES_ANNUAL_NGN',  $v !== false && $v !== '' ? (int) $v : 12000); }
// Optional Paystack Plan code for AUTO-RENEWING monthly dues. Create a monthly
// plan in the Paystack dashboard (amount = AV_DUES_MONTHLY_NGN) and put its
// plan_code (PLN_…) here. When set, the "Pay a month" button starts a recurring
// subscription; when empty, it falls back to a one-time monthly charge.
if (!defined('AV_DUES_PLAN_CODE')) { $v = getenv('AV_DUES_PLAN_CODE'); if ($v !== false && $v !== '') define('AV_DUES_PLAN_CODE', $v); }
// Google sign-in (config.php or env). Absent ⇒ the "Continue with Google" button stays disabled.
foreach (['AV_GOOGLE_CLIENT_ID', 'AV_GOOGLE_CLIENT_SECRET'] as $k) {
    if (!defined($k)) { $v = getenv($k); if ($v !== false && $v !== '') define($k, $v); }
}
// Document storage on Google Drive (service account). Absent ⇒ docs fall back to local /uploads.
foreach (['AV_GDRIVE_SERVICE_ACCOUNT', 'AV_GDRIVE_FOLDER_ID'] as $k) {
    if (!defined($k)) { $v = getenv($k); if ($v !== false && $v !== '') define($k, $v); }
}
// SMTP / email. config.php normally defines these; ALSO accept env so the
// documented SetEnv-based setup actually works. Without them, Mailer reports
// "not configured" and silently skips EVERY email — including sign-in codes
// and verification links. SMTP_PASSWORD falls back to the AV_SMTP_PASSWORD
// alias the donation config already uses.
foreach (['SMTP_HOST', 'SMTP_PORT', 'SMTP_USERNAME', 'SMTP_SECURE', 'FROM_EMAIL', 'FROM_NAME', 'ADMIN_EMAIL'] as $k) {
    if (!defined($k)) { $v = getenv($k); if ($v !== false && $v !== '') define($k, $v); }
}
// Accept the Africa GATES / NextGenGen (Brevo) env naming too, so one .env style
// works across the sister apps: SMTP_USER, SMTP_PASS, MAIL_FROM_ADDRESS/NAME.
$__envfirst = static function (array $keys) { foreach ($keys as $k) { $v = getenv($k); if ($v !== false && $v !== '') return (string) $v; } return null; };
if (!defined('SMTP_USERNAME')) { $v = $__envfirst(['SMTP_USERNAME', 'SMTP_USER']); if ($v !== null) define('SMTP_USERNAME', $v); }
if (!defined('SMTP_PASSWORD')) { $v = $__envfirst(['SMTP_PASSWORD', 'SMTP_PASS', 'AV_SMTP_PASSWORD']); if ($v !== null) define('SMTP_PASSWORD', $v); }
if (!defined('FROM_EMAIL'))    { $v = $__envfirst(['FROM_EMAIL', 'MAIL_FROM_ADDRESS']); if ($v !== null) define('FROM_EMAIL', $v); }
if (!defined('FROM_NAME'))     { $v = $__envfirst(['FROM_NAME', 'MAIL_FROM_NAME']); if ($v !== null) define('FROM_NAME', $v); }
if (!defined('SMTP_VERIFY')) { $v = getenv('SMTP_VERIFY'); if ($v !== false && $v !== '') define('SMTP_VERIFY', !in_array(strtolower((string) $v), ['0', 'false', 'no', 'off'], true)); }

// The Workspace domain whose VERIFIED accounts are recognised as real org members.
if (!defined('AV_ORG_DOMAIN')) define('AV_ORG_DOMAIN', getenv('AV_ORG_DOMAIN') ?: 'afrovanguard.org.ng');

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/UploadLimit.php';
UploadLimit::guard();                     /* a form post over the host's limit is answered in plain words, not as an empty form (ADR 0120) */
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Bio.php';            /* one limit and one tidy for every bio (ADR 0050) */
require_once __DIR__ . '/DiaryVisitor.php';   // who is reading, for counting only
require_once __DIR__ . '/DiaryRepository.php';
require_once __DIR__ . '/DiaryJournal.php';
// Notebooks, entry tabs and the finding half (tags / pin / archive / search).
// Loaded beside DiaryJournal because all three reach into diary_entries and
// have to agree with it about the columns they each add.
require_once __DIR__ . '/DiaryNotebooks.php';
require_once __DIR__ . '/DiaryTabs.php';
require_once __DIR__ . '/DiaryOrganise.php';
require_once __DIR__ . '/DiaryFollows.php';
require_once __DIR__ . '/AcademyRepository.php';
require_once __DIR__ . '/Ngv.php';
require_once __DIR__ . '/NgvDb.php';       // separate NextGen Vanguard database (isolated connection)
require_once __DIR__ . '/NgvLedger.php';   // NGV money: membership, commitment, training fee, fines
require_once __DIR__ . '/NgvAccess.php';   // who may do what on the NGV desks: trusts, centre scope, the auditor
require_once __DIR__ . '/NgvClock.php';    // the programme clock: real end date, time away, leave on agreed terms
require_once __DIR__ . '/NgvProgrammeFee.php'; // NGV programme fee: worked off through the internship (the MoU)
require_once __DIR__ . '/NgvRegistration.php'; // NGV: apply online, finish registering at a CACENTRE
require_once __DIR__ . '/NgvReferees.php';     // NGV: two character references, asked at invitation, chased
require_once __DIR__ . '/NgvGuarantor.php';    // NGV: every vanguard has a guarantor seen in person
require_once __DIR__ . '/NgvEmailProof.php';  // NGV: a 6-digit code proves the address before the form
require_once __DIR__ . '/NgvMember.php';   // NGV participant/certifications domain (money delegates to NgvLedger)
require_once __DIR__ . '/NgvReading.php';  // the 24-book challenge: claims, checks, verification
require_once __DIR__ . '/NgvCourses.php';     /* the courses half of the learning record — mostly external, their own target */
require_once __DIR__ . '/NgvJourney.php';  // NGV 2.0: levels, the 8-point score, engines, schools
require_once __DIR__ . '/NgvDamage.php';   // NGV equipment/premises damage, reported → assessed → outcome
require_once __DIR__ . '/Appeals.php';    // fundraising appeals: campaigns, daily/weekly needs, updates
require_once __DIR__ . '/GivePlace.php';  // "give an amount, we place it": urgency queue, plan, settle on verified money
require_once __DIR__ . '/Summit.php';       // D'Vanguard National Summit seat registrations
require_once __DIR__ . '/AuthPolicy.php';
require_once __DIR__ . '/Otp.php';
require_once __DIR__ . '/LmsAuth.php';
// The "signed in" hint (LmsAuth::HINT) without a session cookie at all is stale:
// clear it so a static page's nav stops offering My portal after sign-out elsewhere.
if (PHP_SAPI !== 'cli' && !empty($_COOKIE[LmsAuth::HINT]) && empty($_COOKIE[LmsAuth::COOKIE])) LmsAuth::hint(false);
/* Handing a signed-in member across to the CACENTRE CRM. Loaded here beside
   LmsAuth because the portal needs it to decide whether to show the link. */
require_once __DIR__ . '/CacSso.php';
require_once __DIR__ . '/CacBridge.php';  /* a failing CACENTRE link is told to the admins, not the members */
require_once __DIR__ . '/DirectoryPush.php';
require_once __DIR__ . '/CacMail.php';        /* CACENTRE's bulk mail, sent from here under this site's name */  /* this site's roster, pushed to CACENTRE's person directory */
require_once __DIR__ . '/GatePass.php';
require_once __DIR__ . '/Birthdays.php';        /* members' birthdays (the team's are in people.php) */
require_once __DIR__ . '/Milestones.php';       /* years with us, programme days, books: celebrated once each */
require_once __DIR__ . '/GateAttendance.php';   /* what the gate reports back about members */
require_once __DIR__ . '/MemberCards.php';      /* the secure and printed cards the gate reads */
require_once __DIR__ . '/NgvCard.php';          /* the NGV ID card and the one standing it prints */
require_once __DIR__ . '/MemberRoster.php';     /* the member desk: create, manage, import */
require_once __DIR__ . '/MemberEvaluation.php'; /* how one member is doing: attendance, commitments, growth, money, NGV */
require_once __DIR__ . '/MemberFollowUps.php';  /* who follows up on a member who needs attention, by when, and what happened */
require_once __DIR__ . '/Csv.php';              /* a CSV a spreadsheet will not execute — every export goes through it */
require_once __DIR__ . '/MemberDesk.php';       /* notes, activity, export and messages on the member desk */
require_once __DIR__ . '/Centres.php';
require_once __DIR__ . '/VanQuest.php';     /* VanQuest players: seats, onboarding, community */
require_once __DIR__ . '/Approvals.php';
require_once __DIR__ . '/MemberRequests.php';   /* a member asks from their own portal; an admin decides */        /* an admin's sensitive member acts wait for a second person (as NGG's do) */          /* the centres members belong to, one list with codes (as NGG keeps them) */
require_once __DIR__ . '/MemberRoles.php';      /* the work roles members hold, kept as one list with descriptions */
require_once __DIR__ . '/Membership.php';
require_once __DIR__ . '/AcademyPricing.php';  /* the Academy membership price, set in the Studio */       /* dues membership: state, grant, lifetime, cancel */
require_once __DIR__ . '/AcademyDonation.php';  /* Academy membership by donation, from $20 a year */       /* dues membership: state, grant, lifetime, cancel */
require_once __DIR__ . '/MemberVerification.php'; /* being a member is an act with a record, not an email domain */
require_once __DIR__ . '/BankGifts.php';        /* bank-transfer gifts: one admin records, another verifies */
require_once __DIR__ . '/OfflinePayments.php';  /* offline payments, credited once the receipt is verified */
require_once __DIR__ . '/MemberStatement.php';  /* the wallet: every ledger's money on one statement, read only */
require_once __DIR__ . '/NgvIntake.php';        /* NGG promotions to NGV become NGV accounts here */
require_once __DIR__ . '/Backups.php';          /* daily encrypted copies of both databases (tasks/cron.php) */
require_once __DIR__ . '/NgvFines.php';         /* NGV fines: catalogue, issue, list, import with smart assignment */
require_once __DIR__ . '/CacTasks.php';   /* the console's tasks, read for the portal */
require_once __DIR__ . '/CacGoalspace.php';   /* CACENTRE's Goal workspaces, worked inline on the Tasks page */
require_once __DIR__ . '/CacWeek.php';    /* this week at CACENTRE; portal tasks that count toward it */
require_once __DIR__ . '/CacGoals.php';   /* CACENTRE's goals, mirrored here and planned into tasks */
require_once __DIR__ . '/CacOnsite.php';  /* who works at CACENTRE day to day: only they get its work */
require_once __DIR__ . '/TaskCalendar.php'; /* due dates on working days, and what is coming up */
require_once __DIR__ . '/TaskQuality.php';  /* a drafted task must be one somebody can act on */
require_once __DIR__ . '/CacInventory.php'; /* and its register, for the same reason */
require_once __DIR__ . '/CacLeads.php';    /* and the follow-ups a member owes */
require_once __DIR__ . '/CacWifi.php';     /* and their Wi-Fi: CACENTRE runs it, the PIN is shown here */
require_once __DIR__ . '/Greeting.php';        /* the line at the top of Today: picked, not stored */
require_once __DIR__ . '/GrowthSignature.php'; /* Today's growth signature, each bar from the record */
require_once __DIR__ . '/LmsRepository.php';
require_once __DIR__ . '/LessonA11y.php';
require_once __DIR__ . '/LmsCourseware.php';
require_once __DIR__ . '/CertRegister.php';   /* the certificate register: revoke never deletes, every change audited */
require_once __DIR__ . '/CourseRules.php';    /* Phase 2: enrolment, lesson order, minimum time, pledge, exceptions */
require_once __DIR__ . '/CourseSchedule.php'; /* ADR 0077: when a course is available (enrolment window, start, end) */
require_once __DIR__ . '/QuizEngine.php';     /* Phase 2: drawn quiz attempts, limits, the wait, answer hiding */
require_once __DIR__ . '/CourseFacts.php';    /* Phase 2: one source for a course page's length, delivery, pass mark, price */
require_once __DIR__ . '/AcademyPeople.php';  /* learners and members in one list, with their Academy progress */
require_once __DIR__ . '/Thumbs.php';
require_once __DIR__ . '/Analytics.php';
Analytics::start();   // the Google Analytics tag on every HTML page (lib/Analytics.php)
require_once __DIR__ . '/LmsCoach.php';
require_once __DIR__ . '/LmsDrip.php';
require_once __DIR__ . '/CourseTeam.php';     /* who teaches a course, and what each role may do — the one rule */
require_once __DIR__ . '/CourseInvites.php';  /* putting people on a team by email: invitations for those without an account */
require_once __DIR__ . '/Grading.php';        /* graded items, weights, the pass mark, a learner's standing */
require_once __DIR__ . '/GradingWork.php';    /* submissions, marking, moderation, release, the daily digest */
require_once __DIR__ . '/PeerReview.php';     /* learners reviewing each other's work */
require_once __DIR__ . '/LiveAssess.php';     /* live assessment sessions: booking, the panel, absences, reminders */
require_once __DIR__ . '/LearnerFeedback.php'; /* learners' written feedback on a course, read by its whole team */
require_once __DIR__ . '/Observations.php';   /* Academy staff observe teaching */
require_once __DIR__ . '/Scorecard.php';      /* an instructor's scorecard: every figure derived, each with its count */
require_once __DIR__ . '/PanelReview.php';    /* Phase 3: the end-of-course presentation, judged by an independent panel, gates the certificate */
require_once __DIR__ . '/GoogleAuth.php';
require_once __DIR__ . '/CfisCheckout.php';  /* CACENTRE collects where this site has no merchant account */
require_once __DIR__ . '/CfisRequests.php';  /* a member asks CACENTRE finance for money */
require_once __DIR__ . '/CfisPairing.php';   /* and collects its signing key from CFIS, rather than a person carrying it */
require_once __DIR__ . '/Payments.php';
require_once __DIR__ . '/Donations.php';       /* the donation store, and what a card charge becomes */
require_once __DIR__ . '/PaymentWebhook.php';  /* one front door: the gateway posts to one address, the kind decides the owner */
// Email is sent exclusively through PHPMailer (see lib/Mailer.php). The former
// hand-rolled SMTP client (lib/Smtp.php) is retired and no longer loaded.
require_once __DIR__ . '/AppsScriptMail.php';   /* the site's own Google Apps Script mail road */
require_once __DIR__ . '/Mailer.php';
require_once __DIR__ . '/Notify.php';
require_once __DIR__ . '/Events.php';
require_once __DIR__ . '/Webhooks.php';
require_once __DIR__ . '/AppTokens.php';
require_once __DIR__ . '/AvBot.php';
require_once __DIR__ . '/Gemini.php';
require_once __DIR__ . '/OpenAi.php';
require_once __DIR__ . '/AiModels.php';   // retired models are never sent; a gone one is swapped for its successor (lib/AiModels.php)
require_once __DIR__ . '/AiCompat.php';   // Groq and the other OpenAI-wire endpoints
require_once __DIR__ . '/AvRouter.php';   // which model answers which job, and the call ledger
require_once __DIR__ . '/AiOps.php';     // cron heartbeat, model spend, and the alert list
require_once __DIR__ . '/ChatBot.php';   // the Google Chat task bot
require_once __DIR__ . '/AvEvents.php';
require_once __DIR__ . '/SiteEvents.php';       /* our own events, and Africa GATES', as one list */
require_once __DIR__ . '/Mentorship.php';
require_once __DIR__ . '/MentorAcademy.php';  // what a mentor must know before accepting anyone
require_once __DIR__ . '/MentorPortal.php';   // the read model behind /coi/mentor/
require_once __DIR__ . '/Quest.php';          // the Quest's rules, vendored from van-quest
require_once __DIR__ . '/QuestRules.php';     // every priced line of the Quest, switchable
require_once __DIR__ . '/QuestPoints.php';    // the Quest's points, kept apart from the gate's
require_once __DIR__ . '/Conduct.php';        // a mentor's fines and awards, approved by the compliance committee
require_once __DIR__ . '/QuestRecord.php';      // a member's Quest record
require_once __DIR__ . '/Sanctions.php';        // due process for every sanction outside Conduct (docs/enforcement.md)
require_once __DIR__ . '/LearnerActions.php';   // revoke/reset/unenrol a learner with a reason and a notice
require_once __DIR__ . '/Safeguarding.php';     // concerns go to the lead, never to anybody they name
require_once __DIR__ . '/Guardians.php';         // a minor's verified parent is copied on adverse notices
require_once __DIR__ . '/SupportPerson.php';     // somebody a member chooses is copied on their notices
require_once __DIR__ . '/Nudges.php';           // reminders: sent once, bell and email, a daily staff list
require_once __DIR__ . '/EngageChannels.php';  // member messages: portal, email, SMS (Termii, Africa's Talking), WhatsApp (Kapso)
require_once __DIR__ . '/EngageContacts.php';  // WhatsApp for People-page members with no account (ADR 0166)
require_once __DIR__ . '/WhatsAppWebhook.php';  // Meta's WhatsApp delivery reports, when WhatsApp goes straight to Meta (ADR 0170)
require_once __DIR__ . '/StaffContacts.php';   // who staff alerts reach: Studio Super Admins by email, the NGV mailboxes
require_once __DIR__ . '/EngageLibrary.php';   // member messages: the words, seasons and ethos-tagged declarations
require_once __DIR__ . '/EngageLevels.php';    // member messages: engagement levels from signals and activity
require_once __DIR__ . '/EngageLists.php';     // member messages: the lists a broadcast goes to
require_once __DIR__ . '/EngagePersonal.php';  // member messages: what is true about each member, for their own copy
require_once __DIR__ . '/EngageGuard.php';     // member messages: provider limits, quiet hours, retries
require_once __DIR__ . '/EngageAi.php';        // member messages: AI drafting, rework, timing, personalising
require_once __DIR__ . '/EngageBroadcasts.php';// member messages: one-off broadcasts with two-person approval
require_once __DIR__ . '/EngageCampaigns.php'; // member messages: a campaign of broadcasts drafted whole by AI, approved by a second person (ADR 0123)
require_once __DIR__ . '/EngageSmart.php';     // …stop once they act, each member's best time, results, lessons for the AI (ADR 0151)
require_once __DIR__ . '/FormGuard.php';      // protection for every public form: block list, limits, Turnstile, spam score, held queue
require_once __DIR__ . '/EngageWorker.php';    // member messages: the Cloudflare Worker's pull/report protocol
require_once __DIR__ . '/Engage.php';          // member messages: daily affirmation, weekly digest, onboarding — each sent once
require_once __DIR__ . '/AffirmationCard.php';
require_once __DIR__ . '/MemberMessage.php';
require_once __DIR__ . '/BirthdayGifts.php';
require_once __DIR__ . '/ProfileReview.php';
require_once __DIR__ . '/MemberWallet.php';   // the member turns their wallet on: account and terms, no money moved (ADR 0125)
require_once __DIR__ . '/MemberOccasions.php';   // special days beyond the birthday, shared by choice (ADR 0126)
require_once __DIR__ . '/MemberExchange.php';    // members' needs and offers, matched by skill and checked by staff; the business directory (ADR 0127)
require_once __DIR__ . '/MemberImpact.php';      // impact confirmed by someone near, lives impacted, value badges, the year report (ADR 0128)
require_once __DIR__ . '/MemberJourney.php';  // the twelve steps of engagement, read from records; next best actions (ADR 0125)
require_once __DIR__ . '/HolidayGift.php';    // every member claims a holiday gift: the card, a badge and a physical gift; sign-in and profile tracked (ADR 0124)
require_once __DIR__ . '/EngagementBoard.php';  // every member's journey steps and use of the portal, on one board (ADR 0131)
require_once __DIR__ . '/BirthdayMessage.php';
require_once __DIR__ . '/YearLetter.php';
require_once __DIR__ . '/YearWrapped.php';
require_once __DIR__ . '/EngageTemplates.php';  // the Studio's message templates (engage_templates), seeded with everyday and year-end ones
require_once __DIR__ . '/MemberVisits.php';   // when members use the site and which sections, per day // the day's published affirmation as a public page and an image, to share
require_once __DIR__ . '/QuestMoney.php';     // points against fines by income bracket, month by month
require_once __DIR__ . '/PortalNav.php';      // the member portal's sections, one registry
require_once __DIR__ . '/QuestLadder.php';    // demotions, suspensions and fines the manual calls for, suggested to a person
require_once __DIR__ . '/QuestAdvisor.php';   // figures and AI proposals on the catalogue; a person applies them
require_once __DIR__ . '/QuestDesk.php';      // the read model behind the Quest desk (/coi/compliance/)
require_once __DIR__ . '/SiteHome.php';       // the homepage hero as content: draft, preview, publish, history
require_once __DIR__ . '/Media.php';          // the Studio's media library: chunked upload, image edits
require_once __DIR__ . '/SitePages.php';          // the Studio's Pages editor: every public page's words, links, pictures
require_once __DIR__ . '/SiteSettings.php';      // the details every page shares (footer email, place, social links)
require_once __DIR__ . '/Cms.php';               // the content store: drafts, revisions, review, scheduling
require_once __DIR__ . '/Prefs.php';
require_once __DIR__ . '/A11y.php';    // the visitor's display settings (the Accessibility panel)
require_once __DIR__ . '/Notifications.php';
require_once __DIR__ . '/AcademyNudges.php';
require_once __DIR__ . '/AdminAudit.php';
require_once __DIR__ . '/AdminRoles.php';
require_once __DIR__ . '/AdminMfa.php';   /* a second factor on the Studio, ported from NGG */
require_once __DIR__ . '/SuperAdmin.php';
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Sitemap.php';
require_once __DIR__ . '/Reports.php';
require_once __DIR__ . '/SiteFacts.php';     // the one fact sheet: llms.txt, Chioma, the community bot       // published reports: /reports/ (docs/REPORTS.md)
require_once __DIR__ . '/AuthArt.php';
require_once __DIR__ . '/Cloudinary.php';
require_once __DIR__ . '/Drive.php';
require_once __DIR__ . '/GoogleWorkspace.php';
require_once __DIR__ . '/GoogleWorkspaceUser.php';
require_once __DIR__ . '/GoogleWatch.php';
require_once __DIR__ . '/AvAutomation.php';
require_once __DIR__ . '/Collab.php';
require_once __DIR__ . '/AttendeeBot.php';
require_once __DIR__ . '/Recurrence.php';  /* how a meeting repeats: one rule for Google, the list, the clock and the minutes */
require_once __DIR__ . '/Meetings.php';
require_once __DIR__ . '/Recorder.php';    /* the Meeting Recorder extension's uploads → Meetings */
require_once __DIR__ . '/CacInbound.php';     /* one check for every door CACENTRE calls */
require_once __DIR__ . '/CacMeetings.php';
require_once __DIR__ . '/CacSend.php';        /* CACENTRE's email, sent by this site's mail */    /* CACENTRE staff schedule and read meetings here */
require_once __DIR__ . '/Storage.php';
require_once __DIR__ . '/CardPhoto.php';   /* member card photos: framed, resampled, enhanced */
require_once __DIR__ . '/Tts.php';
require_once __DIR__ . '/Chioma.php';
require_once __DIR__ . '/AvRules.php';
require_once __DIR__ . '/AvKnowledge.php';
require_once __DIR__ . '/AvPrompts.php';
// The AI's tools, its window onto the web, and the loop that lets it use them.
require_once __DIR__ . '/Commitments.php';
require_once __DIR__ . '/AvWeb.php';
require_once __DIR__ . '/AvTools.php';
require_once __DIR__ . '/StudioToday.php';     /* the Overview's "waiting on you": every queue that needs a person */
require_once __DIR__ . '/QueueOwners.php';     /* who owns each queue item, by when; late items escalate */
require_once __DIR__ . '/Reconcile.php';       /* unapplied money as a queue; the daily Paystack sweep */
require_once __DIR__ . '/NgvExports.php';      /* NGV ledger, arrears and attendance as CSV */
require_once __DIR__ . '/ReportPacks.php';
require_once __DIR__ . '/AccessReview.php';
require_once __DIR__ . '/SettingsHistory.php';
require_once __DIR__ . '/PrivacyRequests.php'; /* a member's copy of their data; correction and erasure cases with a deadline */ /* every version of the NGV page, fees and fine catalogue */    /* last used, dormant admins, quarterly attestation, cover while away */     /* the monthly finance pack and the quarterly board pack */
require_once __DIR__ . '/AvAgent.php';
require_once __DIR__ . '/AvLab.php';
// The engine that acts on the rules: meeting cadence, the escalation ladder and
// relationship health (report §13, §14, §15). Loads after Mentorship, AvRules,
// AvPrompts and Notifications, all of which it reads.
require_once __DIR__ . '/Accountability.php';
// The leadership brief (report §21, §31, §38). Loads after Accountability,
// Levels and Commitments — it reads all three to count its figures.
require_once __DIR__ . '/Brief.php';
// Agenda drafting (report §7, §8). Reads Meetings and Commitments; proposes
// only — the chair approves before anything reaches meetings.agenda.
require_once __DIR__ . '/Agenda.php';
// AI-assisted promotion review (report §20). Reads Levels and Mentorship;
// recommends only — mem_save remains the one path that changes a level.
require_once __DIR__ . '/Promotion.php';
// Circles of Influence: one Lead and five Vanguards, each place an active mentorship
// (docs/circle-of-influence-PLAN.md, ADR 0013). After Mentorship, Levels and AvRules.
require_once __DIR__ . '/Circles.php';
require_once __DIR__ . '/CircleSessions.php';
require_once __DIR__ . '/InfluenceJournal.php';
require_once __DIR__ . '/InfluenceReports.php';
require_once __DIR__ . '/LeadFeedback.php';
require_once __DIR__ . '/CoiDashboard.php';    /* the COI at a glance for staff: reads only (ADR 0154) */
require_once __DIR__ . '/LeadershipPath.php';
require_once __DIR__ . '/CircleNetwork.php';
// In-meeting time management (report §10). Reads the agenda §7 produced and
// warns against it; the portal countdown is exact, cron is the backstop.
require_once __DIR__ . '/MeetingClock.php';
require_once __DIR__ . '/Volunteers.php';       /* volunteer teams, roles, hours, the hub */
require_once __DIR__ . '/VolunteerProjects.php'; /* the projects volunteers serve, and as what */
require_once __DIR__ . '/PersonRecord.php';      /* a People profile's record, read live: member since, tasks, projects executed */
require_once __DIR__ . '/MeetingDiary.php';      /* meeting notes posted from Claude: Diary entry, attendance, quarterly commitment, CPI, certificates (ADR 0024) */
require_once __DIR__ . '/MeetingFolders.php';    /* meeting diaries filed by type and year, actions as tasks, corrections, minutes PDF (ADR 0139) */
require_once __DIR__ . '/McpOAuth.php';          /* the site as an OAuth 2.1 server for MCP clients (ADR 0024) */
require_once __DIR__ . '/McpServer.php';         /* the MCP tools: create_diary, record_attendance, find_member (ADR 0024) */
require_once __DIR__ . '/ProfileAi.php';         /* AI on People profiles: a bio draft, and the team in the assistants' brief (ADR 0025) */
require_once __DIR__ . '/PersonImpact.php';      /* a member's impact record, and their profile in search engines (ADR 0026) */
require_once __DIR__ . '/IndexNow.php';          /* tell Bing, Yandex, Naver, Seznam when a page changes (ADR 0026) */
require_once __DIR__ . '/ProfileAdmin.php';      /* the Studio manages People profiles, with guards (ADR 0027) */
require_once __DIR__ . '/WorkProjects.php';      /* projects members run: evidence, reports, the people involved (ADR 0028) */
require_once __DIR__ . '/ProjectActivity.php';   /* a project's events, collaborations, timeline and documentation */
require_once __DIR__ . '/FaceMatch.php';         /* members recognised in group photos, for those who opt in (ADR 0028) */
require_once __DIR__ . '/PeopleDesk.php';
require_once __DIR__ . '/ProfileGallery.php';
require_once __DIR__ . '/MemberSetup.php';
require_once __DIR__ . '/MemberPicks.php';       /* a role, a project for the session and ideas, picked when joining (ADR 0086) */
require_once __DIR__ . '/GoalCoach.php';         /* a member's own goal in dated steps with free resources (ADR 0086) */
require_once __DIR__ . '/MemberOnboarding.php';  /* the joining step in four parts: about you, time, goal, serve (ADR 0086) */
require_once __DIR__ . '/LoveExchangeFeed.php';   /* Love Exchange needs from Africa GATES, for the newsletter (ADR 0033) */
require_once __DIR__ . '/MemberBreak.php';        /* taking a break at 90 quiet days, and coming back (ADR 0034) */
require_once __DIR__ . '/ReferenceLetters.php';   /* volunteer reference letters, record first (ADR 0036) */
require_once __DIR__ . '/CoiOnboarding.php';      /* a new member's first COI steps, read from records (ADR 0037) */
require_once __DIR__ . '/CoiRegister.php';        /* the founding circles COI 001–009, loaded once by staff (ADR 0142) */
require_once __DIR__ . '/CoiCharter.php';         /* why the COI exists and the principle a member commits to (ADR 0098) */
require_once __DIR__ . '/CircleBoard.php';        /* a circle's own board between sessions: support, opportunities, lessons (ADR 0098) */
require_once __DIR__ . '/CoiActions.php';         /* what a person can do in COI right now, as actions linked to the forms (ADR 0101) */
require_once __DIR__ . '/VerifyHub.php';         /* every document checked at verify.afrovanguard.org.ng (ADR 0038) */
require_once __DIR__ . '/Testimonials.php';      /* testimonies to Afrovanguard and to profiles, AI-read (ADR 0040) */
require_once __DIR__ . '/GoogleReviews.php';     /* Google rating and reviews on the homepage wall (ADR 0040) */
require_once __DIR__ . '/PublicProjects.php';    /* the public, accountable record of projects under each initiative (ADR 0042) */
require_once __DIR__ . '/ProjectReview.php';     /* staff open, check and correct a project from the Studio (ADR 0055) */
require_once __DIR__ . '/PastWork.php';          /* Afrovanguard's work 2017-2025 from the Annual Report, seeded once (ADR 0080) */
require_once __DIR__ . '/ImpactReports.php';
require_once __DIR__ . '/PartnerLogos.php';     /* one logo per partner, on every record it is on (ADR 0082) */
require_once __DIR__ . '/Plan2027.php';         /* the 2027 public plan on the calendar (ADR 0083) */
require_once __DIR__ . '/Gallery.php';           /* the album at /gallery/ (ADR 0042) */
require_once __DIR__ . '/Partnerships.php';      /* partnership enquiries from /partner/ to the Studio inbox (ADR 0048) */
require_once __DIR__ . '/TaskStatus.php';        /* the framework's ten task statuses, read from where a task is (ADR 0061) */
require_once __DIR__ . '/Appointments.php';
require_once __DIR__ . '/RoleDirectory.php';     /* the framework's role catalogue, A–I, that appointments name (ADR 0061) */      /* the people spine: who holds which role, and who they report to (ADR 0060) */
require_once __DIR__ . '/Alignment.php';         /* Daily Alignment: each member's morning from the approved affirmation (ADR 0062) */
require_once __DIR__ . '/Cycles.php';            /* Cycles of Influence: development communities formed from goals (ADR 0063) */
require_once __DIR__ . '/PeopleDashboard.php';   /* the member's and the institution's dashboards, read from the records (ADR 0064) */
require_once __DIR__ . '/MemberStatus.php';      /* one membership status from the engagement level, alumni set by staff (ADR 0060) */
require_once __DIR__ . '/Aspirations.php';       /* a member's own goals for the year, private unless shared (ADR 0060) */
require_once __DIR__ . '/MemberDetails.php';     /* education, availability, skills; saved only with consent (ADR 0060) */
require_once __DIR__ . '/BotShield.php';         /* automated scripts kept off the whole site (ADR 0041); runs at the end of this file */
require_once __DIR__ . '/MeetEvents.php';        /* Google Meet's own events (Workspace Events → Pub/Sub) */
require_once __DIR__ . '/MeetingMinutes.php';   /* answers, minutes draft→review→published, reminders */
require_once __DIR__ . '/MeetingLive.php';
require_once __DIR__ . '/CrmAudiencePush.php';  /* this site's people, pushed (signed) to CACENTRE's CRM */
require_once __DIR__ . '/NggVolunteers.php';    /* NGG's volunteers, fetched (signed) from NGG */
require_once __DIR__ . '/NggPay.php';           /* a member's NGG volunteer pay, read from NGG for their wallet */
require_once __DIR__ . '/NggFineSettle.php';    /* Afrovanguard's fines taken off NGG volunteer pay (integrations/ngg-fines.php) */
require_once __DIR__ . '/VolunteerSeeds.php';   /* NGG volunteers seeded from a file, linked as they sign in */
require_once __DIR__ . '/TaskReport.php';       /* the day's tasks: done, undone, unclaimed */
require_once __DIR__ . '/ProgrammeSessions.php';  /* the year's programme sessions: TONI, MEDI, SUMMER, DOMI */
require_once __DIR__ . '/ProjectCalendar.php';
require_once __DIR__ . '/ExpressionMandate.php';
require_once __DIR__ . '/ExpressionReach.php';    /* Lives Reached: the Expressions' reach added up (ADR 0144) */  /* what each Expression is for, from the Seven Expressions brief (ADR 0144) */
require_once __DIR__ . '/ExpressionHero.php';     /* the hero of each expression's page, set by staff (ADR 0084) */
require_once __DIR__ . '/EventsCalendar.php';     /* the calendar page: events plus programme, anniversary, own schedule, birthdays (ADR 0072) */
require_once __DIR__ . '/TaskLedger.php';       /* what people did with the work they were given */
require_once __DIR__ . '/TaskMatch.php';        /* who a task fits, from people's labels (+ AI) */
require_once __DIR__ . '/Todo.php';             /* the to-do pop-up: one list across both sites */
require_once __DIR__ . '/GoalPlanner.php';      /* tasks come from goals */
require_once __DIR__ . '/GoalTrack.php';        /* how a goal is measured, judged and forecast, and how its steps move it */
require_once __DIR__ . '/GoogleHub.php';        /* Google Workspace, as part of the portal */
require_once __DIR__ . '/VolunteerWork.php';    /* opportunities, kudos, people, the service letter */      /* live capture: Google Meet, notetaker, QR check-in, room captions */
require_once __DIR__ . '/AvSettings.php';
// Publish Studio-managed credentials into the process environment, so classes
// that read a bare getenv() (Meetings::botProvider() among them) see them without
// any change of their own. Config::get() consults the same store first.
AvSettings::apply();
require_once __DIR__ . '/AiKnowledge.php';
require_once __DIR__ . '/Levels.php';
require_once __DIR__ . '/IQ.php';
require_once __DIR__ . '/ErrorPoem.php';
// The public site index, shared by search.php and Chioma's site_search tool.
require_once __DIR__ . '/SiteSearch.php';
require_once __DIR__ . '/SiteLanguages.php';    /* the language picker: African languages through Google's free engine, on choice (ADR 0056) */
require_once __DIR__ . '/ChiomaTools.php';
require_once __DIR__ . '/ChiomaMarkdown.php';
// Keeps the static pages' navigation in step with av_nav_model().
require_once __DIR__ . '/NavSync.php';

av_harden_errors();

// Keep the AI assistants' knowledge fresh: every domain event invalidates the
// cached "site brief" so Chioma / AvBot are re-fed on the next reply.
AiKnowledge::boot();
// Membership progression: capture referrals on sign-up.
Levels::boot();
QuestLadder::boot();
// Workspace automation: subscribe event handlers (onboarding, real-time, etc.).
AvAutomation::register();
// Collaboration: feed domain events into the team activity stream.
Collab::bootEvents();

// The founding members (lib/MemberSeed.php): put on the system once, on the
// first web request after deploy — the host has no shell to run a script.
// Web only, so the test suite and CLI tools never seed their throwaway DBs.
require_once __DIR__ . '/MemberSeed.php';
if (PHP_SAPI !== 'cli') MemberSeed::boot();
// The Leadership & Personnel Register (lib/TeamRegister.php) onto the People page, once.
require_once __DIR__ . '/people.php';
require_once __DIR__ . '/TeamRegister.php';
if (PHP_SAPI !== 'cli') TeamRegister::boot();
if (PHP_SAPI !== 'cli') PanelReview::bootSweep();   // certificates held without a required presentation are revoked, once

// Referral links (/…?ref=<memberId>) drop a short-lived cookie that is consumed
// when the invited person creates their account (see Levels::boot()).
if (isset($_GET['ref']) && ctype_digit((string) $_GET['ref']) && empty($_COOKIE['av_ref']) && !headers_sent()) {
    @setcookie('av_ref', (string) (int) $_GET['ref'], ['expires' => time() + 2592000, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
}

/** Academy base URL (subdomain-ready). Defaults to the /academy path. */
if (!defined('ACADEMY_URL')) {
    $env = getenv('AV_ACADEMY_URL');
    define('ACADEMY_URL', $env ?: (rtrim(SITE_URL, '/') . '/academy'));
}
function academy_url(string $path = ''): string { return rtrim(ACADEMY_URL, '/') . '/' . ltrim($path, '/'); }

/** Member portal base URL (subdomain-ready). Set AV_PORTAL_URL to e.g.
 *  https://members.afrovanguard.org.ng to serve the portal on its own host
 *  (same docroot); defaults to the /portal path on the main domain. */
if (!defined('PORTAL_URL')) {
    $env = getenv('AV_PORTAL_URL');
    define('PORTAL_URL', $env ?: (rtrim(SITE_URL, '/') . '/portal'));
}
function portal_url(string $path = ''): string { return rtrim(PORTAL_URL, '/') . '/' . ltrim($path, '/'); }

/**
 * Gate an endpoint behind admin auth: a valid signed session cookie OR a
 * Bearer admin token (break-glass). State-changing cookie requests must
 * also carry a valid CSRF header (call av_csrf_require() in the route).
 */
function require_admin(): void {
    if (!av_admin_token_configured()) {
        json_out(['ok' => false, 'error' => 'Admin is not configured on this server.'], 503);
    }
    // Role-aware: break-glass token = superadmin; member-admins (admin_users) get
    // their level. av_admin_role() returns '' when not an admin at all.
    if (function_exists('av_admin_role') ? av_admin_role() !== '' : (av_admin_cookie_valid() || av_admin_bearer_ok())) {
        /* An auditor looks and changes nothing: every write is refused at the
           one door every admin endpoint passes, before any handler runs. */
        if (function_exists('av_admin_role') && av_admin_role() === 'auditor' && !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
            json_out(['ok' => false, 'code' => 'read_only', 'error' => 'An auditor can look, not change anything.'], 403);
        }
        return;
    }
    json_out(['ok' => false, 'error' => 'Unauthorized.'], 401);
}

/* A newly published Diary entry emails its author's followers (once per entry;
   lib/DiaryFollows.php). Registered here, after both classes are loaded. */
if (class_exists('Events') && class_exists('DiaryFollows')) {
    Events::on('diary.published', static function (array $p): void {
        if (!empty($p['slug'])) (new DiaryFollows())->notifyPublished((string) $p['slug']);
    });
}

/* The connector host, mcp.<site> (ADR 0149), runs without ModSecurity, so it serves the
   connector and nothing else: every other path there is a 404. */
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && class_exists('McpOAuth') && McpOAuth::refused($_SERVER)) {
    http_response_code(404);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo '{"error":"not_found"}';
    exit;
}

/* Automated scripts off the whole site (lib/BotShield.php, ADR 0041). Last, so the block
   list and the rate limiter are loaded; web requests only, never the CLI or the tests. */
BotShield::guard();
