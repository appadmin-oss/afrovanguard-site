<?php
/**
 * tests/run.php — tiny, dependency-free test runner for the data layer.
 *
 *   php tests/run.php
 *
 * Spins up a throwaway SQLite DB, loads the app bootstrap, then includes every
 * tests/*.test.php file. Each test uses ck($label,$cond) and reset_users().
 * Exits non-zero if anything fails (so CI goes red). No PHPUnit needed.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

$dbFile = sys_get_temp_dir() . '/av-test-' . getmypid() . '.db';
@unlink($dbFile); @unlink($dbFile . '-wal'); @unlink($dbFile . '-shm');
// For SQLite the app reads AV_DB_PATH (AV_DB_DSN is only for MySQL/Postgres),
// so set BOTH — this keeps the suite in a throwaway DB and never touches the
// project's db/diary.sqlite.
putenv('AV_DB_PATH=' . $dbFile);
putenv('AV_DB_DSN=sqlite:' . $dbFile);
// NGV runs on its own connection, and NgvDb defaults to db/ngv.sqlite INSIDE the
// project. Without this the suite provisions and writes the developer's real NGV
// database — gitignored, so nobody notices until a test's fixture participants
// turn up on the staff console.
$ngvFile = sys_get_temp_dir() . '/av-test-ngv-' . getmypid() . '.db';
@unlink($ngvFile); @unlink($ngvFile . '-wal'); @unlink($ngvFile . '-shm');
putenv('AV_NGV_DB_PATH=' . $ngvFile);
// And force the DRIVER, not just the path. NgvDb picks MySQL as soon as any of
// AV_NGV_DB_HOST/_NAME/_USER is set — in the environment or in config.php — and
// the NGV tests run DELETE FROM ngv_charges / ngv_payments / ngv_participants.
// On a host configured for a real NGV ledger the path above would be ignored and
// those deletes would land on it. putenv() wins over a config.php constant.
putenv('AV_NGV_DB_DRIVER=sqlite');
putenv('AV_NGV_DB_DSN=sqlite:' . $ngvFile);
putenv('AV_DB_DRIVER=sqlite');
putenv('APP_KEY=ci_test_key_0123456789abcdefghij');
// No outbound mail from the suite. Without this every message shells out to a
// sendmail that is not there — slow, noisy, and one misconfigured CI runner away
// from actually delivering test fixtures to real addresses.
putenv('AV_MAIL_DISABLED=1');
// IndexNow (lib/IndexNow.php) would tell Bing about fixture pages on the live host name: never from a test.
putenv('AV_INDEXNOW=0');
// A Studio read runs due migrations (ADR 0090). Not here: the database is shared
// across files, and seeding the real ladder mid-run changes later files' fixtures.
putenv('AV_MIGRATE_ON_READ=0');

$ROOT = dirname(__DIR__);
require $ROOT . '/lib/bootstrap.php';
// The site ships with no courses. Many Academy tests need some, so the suite
// seeds the old sample catalogue into its throwaway database here, before any
// test (or a server a test starts on this same file) opens it.
require $ROOT . '/tests/fixtures/academy_sample_seed.php';
require $ROOT . '/tests/fixtures/academy_sample_lessons.php';
(static function (): void {
    $pdo = Database::pdo();
    if ((int) $pdo->query('SELECT COUNT(*) FROM courses')->fetchColumn() === 0) av_seed_courses($pdo);
    if ((int) $pdo->query('SELECT COUNT(*) FROM lessons')->fetchColumn() === 0) av_seed_lessons($pdo);
})();

$GLOBALS['__pass'] = 0; $GLOBALS['__fail'] = 0; $GLOBALS['__fails'] = [];

/**
 * The member portal's source, as one string. Since the v2 shell (row 14) the
 * portal is portal/index.php plus one file per view in portal/views/ plus the
 * shell script portal/avp.js; the source checks read all of it, as they read
 * the single v1 file before.
 */
function av_portal_source(): string {
    $root = dirname(__DIR__) . '/portal';
    $src = (string) file_get_contents($root . '/index.php');
    foreach (glob($root . '/views/*.php') ?: [] as $f) $src .= "\n" . (string) file_get_contents($f);
    return $src . "\n" . (string) @file_get_contents($root . '/avp.js');
}

function ck(string $label, bool $cond): void {
    if ($cond) { $GLOBALS['__pass']++; }
    else { $GLOBALS['__fail']++; $GLOBALS['__fails'][] = $label; echo "  \033[31mFAIL\033[0m $label\n"; }
}

/**
 * Render a page entry point and return the HTML it produced.
 *
 * A page assumes it owns the response: it calls header() near the top, before
 * any output. Here it is being included halfway down a test run, so output went
 * to stdout long ago and every one of those calls raises "Cannot modify header
 * information" — 128 of them across the suite, burying the results they are
 * printed among.
 *
 * That warning is an artifact of this harness rather than a defect, so it is
 * suppressed for the duration of the include. The alternative — guarding each
 * header() with headers_sent() in the page — would be worse: the headers in
 * question are `no-store` and `no-referrer` on two public pages that hand out
 * somebody's financial and personal records, and a guard would silently skip
 * them in production exactly when something had gone wrong. Failing loudly is
 * the right behaviour there; it is only here that it is noise.
 *
 * Nothing else is suppressed. Any other warning the page raises still surfaces,
 * which is the whole point of rendering it for real.
 */
/** A test account that has given its joining profile (ADR 0030), so the portal opens for it, not the step. */
function av_test_profile_done(int $uid, string $email): void
{
    MemberSetup::save($uid, $email, av_test_essentials() + ['profession' => 'Technology and software', 'location' => 'Lagos', 'about' => 'A test account, set up for this run.']);
}

/** The details every account gives at joining (ADR 0107), valid, for tests that need a complete profile. */
function av_test_essentials(array $over = []): array
{
    return $over + ['first_name' => 'Test', 'last_name' => 'Member', 'gender' => 'female', 'dob' => '1995-06-14', 'phone' => '0803 123 4567',
                    'ec_name' => 'Ada Member', 'ec_relation' => 'Sibling', 'ec_phone' => '0805 765 4321'];
}

/**
 * The learner has passed the panel presentation on this course: a released, passing result,
 * as PanelReview::release() leaves it. The presentation is required on every course (ADR 0047),
 * so a test about something else (grading, programmes, the register) that needs a certificate
 * calls this for its learner. Idempotent per learner and course.
 */
function av_test_presented(int $uid, int $cid, float $pct = 80.0): void
{
    PanelReview::ensure();
    $pdo = Database::pdo();
    $q = $pdo->prepare("SELECT 1 FROM panel_results WHERE user_id = ? AND course_id = ? AND passed = 1 AND released_at <> ''");
    $q->execute([$uid, $cid]);
    if ($q->fetchColumn()) return;
    $now = gmdate('Y-m-d H:i:s');
    $pdo->prepare("INSERT INTO panel_results (booking_id, course_id, user_id, agreed_pct, passed, mean_pct, spread, agreed_by, agreed_at, released_by, released_at) VALUES (?,?,?,?,1,?,0,'test','" . $now . "','test','" . $now . "')")
        ->execute([-random_int(1, PHP_INT_MAX >> 1), $cid, $uid, $pct, $pct]);
}

function render_page(string $path, array $get = [], array $post = []): string
{
    $keepGet = $_GET; $keepPost = $_POST;
    $_GET = $get; $_POST = $post;
    $prev = null;
    $prev = set_error_handler(static function (int $no, string $msg, string $file = '', int $line = 0) use (&$prev) {
        if (str_contains($msg, 'Cannot modify header information')) return true;   // handled: swallow
        /* Everything else goes back where it would have gone. Chaining to the
           handler that was already installed rather than returning false
           matters: false falls through to PHP's INTERNAL handler, which would
           silently bypass a caller's own. */
        return $prev !== null ? $prev($no, $msg, $file, $line) : false;
    });
    ob_start();
    /* A page that throws must not look like a page that rendered nothing: the
       assertions downstream are all "does this HTML contain…", and an empty
       string quietly satisfies every negative one of them. */
    try { require $path; }
    catch (Throwable $e) { echo "\n<!-- render_page: threw " . get_class($e) . ': ' . $e->getMessage() . " -->"; }
    $html = (string) ob_get_clean();
    restore_error_handler();
    $_GET = $keepGet; $_POST = $keepPost;
    return $html;
}

/** Fresh set of three users (ids 1-3) for a test file to build on. */
function reset_users(): void {
    $db = Database::pdo();
    foreach (['user_notifications','user_reminders','team_cards','team_polls','team_poll_votes','team_goals','team_links','team_events','team_standups','collab_tasks','user_prefs'] as $t) {
        try { $db->exec('DELETE FROM ' . $t); } catch (Throwable $e) {}
    }
    $db->exec('DELETE FROM lms_users');
    $db->exec("INSERT INTO lms_users (id,name,email,password_hash) VALUES (1,'Ada','a@x.co','x'),(2,'Bode','b@x.co','x'),(3,'Chidi','c@x.co','x')");
}

$files = glob(__DIR__ . '/*.test.php') ?: [];
// `php tests/run.php security ngvpay` runs only the files whose names contain a word given.
$only = array_slice($argv ?? [], 1);
if ($only) $files = array_values(array_filter($files, static fn($f) => (bool) array_filter($only, static fn($w) => str_contains(basename($f), $w))));
foreach ($files as $f) {
    echo "\n# " . basename($f) . "\n"; require $f;
    /* A statement left half-read in a global holds an SQLite read snapshot open
       on the shared connection for the rest of the run. Harmless while this is
       the only process — but a test that has another process write the same
       database (the payment race, the webhook over HTTP) then finds every
       later write here refused as "database is locked", because a connection
       may not write from a stale snapshot. Close them between files. */
    foreach ($GLOBALS as $__v) { if ($__v instanceof PDOStatement) $__v->closeCursor(); }
}

@unlink($dbFile); @unlink($dbFile . '-wal'); @unlink($dbFile . '-shm');
@unlink($ngvFile); @unlink($ngvFile . '-wal'); @unlink($ngvFile . '-shm');

echo "\n" . str_repeat('─', 48) . "\n";
if ($GLOBALS['__fail'] === 0) {
    echo "\033[32mOK\033[0m — {$GLOBALS['__pass']} assertions passed across " . count($files) . " file(s)\n";
    exit(0);
}
echo "\033[31mFAILED\033[0m — {$GLOBALS['__fail']} of " . ($GLOBALS['__pass'] + $GLOBALS['__fail']) . " assertions failed:\n";
foreach ($GLOBALS['__fails'] as $l) echo "  • $l\n";
exit(1);
