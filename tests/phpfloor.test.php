<?php
/* The PHP floor. The host's PHP is set in its panel and can change under us, and
   one dependency needing a newer PHP took every page down with a raw Composer
   message. So: every locked package must run on the floor, Composer's own
   platform check (which prints to visitors) stays off, and our guard below the
   floor shows the site's own 503 page and logs the reason. */
declare(strict_types=1);
require_once __DIR__ . '/../lib/bootstrap.php';
$r = AV_ROOT;

$cj = json_decode((string) file_get_contents("$r/composer.json"), true);
ck('php floor: composer resolves for PHP 8.1', ($cj['config']['platform']['php'] ?? '') === '8.1.0');
ck('php floor: Composer\'s platform check is off, so it never prints to a visitor', ($cj['config']['platform-check'] ?? null) === false);
ck('php floor: and no platform_check.php is shipped', !is_file("$r/vendor/composer/platform_check.php")
   && !str_contains((string) file_get_contents("$r/vendor/composer/autoload_real.php"), 'platform_check'));

/* Lowest PHP an alternative of a constraint admits, as [major, minor]. */
$floorOf = static function (string $c): array {
    $best = [99, 99];
    foreach (preg_split('/\s*\|\|?\s*/', $c) as $alt) {
        if (!preg_match('/(\d+)\.(\d+)/', $alt, $m)) { $best = [0, 0]; continue; }
        $v = [(int) $m[1], (int) $m[2]];
        if ($v[0] < $best[0] || ($v[0] === $best[0] && $v[1] < $best[1])) $best = $v;
    }
    return $best;
};
$lock = json_decode((string) file_get_contents("$r/composer.lock"), true);
$tooNew = [];
foreach ((array) ($lock['packages'] ?? []) as $p) {
    $php = (string) ($p['require']['php'] ?? '');
    if ($php === '') continue;
    [$maj, $min] = $floorOf($php);
    if ($maj > 8 || ($maj === 8 && $min > 1)) $tooNew[] = $p['name'] . ' ' . $p['version'] . ' (' . $php . ')';
}
ck('php floor: every locked package runs on PHP 8.1' . ($tooNew ? ' — not: ' . implode(', ', $tooNew) : ''), $tooNew === []);
ck('php floor: the lock was resolved with the pin', ($lock['platform-overrides']['php'] ?? '') === '8.1.0');
ck('php floor: the checker itself sees a too-new constraint', $floorOf('^8.2') === [8, 2] && $floorOf('8.2 - 8.5') === [8, 2] && $floorOf('^7.4 || ^8.0') === [7, 4]);

$bs = (string) file_get_contents("$r/lib/bootstrap.php");
$q  = (string) file_get_contents("$r/lib/quiet.php");
ck('php floor: the guard runs before any library loads', strpos($bs, "require_once __DIR__ . '/quiet.php';") !== false
   && strpos($bs, "require_once __DIR__ . '/quiet.php';") < strpos($bs, "require_once AV_ROOT . '/vendor/autoload.php'"));
ck('php floor: whatever a page loads first, it passes through quiet.php', str_contains((string) file_get_contents("$r/lib/security.php"), "require_once __DIR__ . '/quiet.php';"));
ck('php floor: below it, visitors get the branded 503 page or a plain JSON error', str_contains($q, 'if (PHP_VERSION_ID < 80100)') && str_contains($q, 'av_quiet_answer(503);')
   && str_contains($q, "\$page = AV_ROOT . '/' . (\$code === 503 ? '503' : '500') . '.html';") && str_contains($q, '"ok":false'));
ck('php floor: the version goes to the log, never onto the page', str_contains($q, "error_log('[afrovanguard] PHP ' . PHP_VERSION") && substr_count($q, 'PHP_VERSION . ') === 1);
ck('no raw errors: on the web, PHP\'s own error display is off', str_contains($q, "@ini_set('display_errors', '0');") && str_contains($q, "if (PHP_SAPI !== 'cli')"));
ck('no raw errors: an uncaught error or a crash gets the branded page, the reason goes to the log', str_contains($q, 'set_exception_handler(') && str_contains($q, 'register_shutdown_function(') && substr_count($q, 'av_quiet_answer(500);') === 2);
ck('no raw errors: quiet.php parses on old PHP (no str_contains, match or arrow functions)', !preg_match('/str_contains\(|\bmatch\s*\(|\bfn\s*\(|\?->/', $q));
ck('no raw errors: the host is told the same before any page runs (.user.ini)', preg_match('/^display_errors = Off$/m', (string) @file_get_contents("$r/.user.ini")) === 1);
ck('php floor: the 503 page is there to send', is_file("$r/503.html"));

/* The two libraries that moved down still work. */
ck('php floor: the QR library draws an SVG', str_starts_with(AdminMfa::qr('otpauth://totp/x?secret=ABC'), '<svg'));
$ci = (string) file_get_contents("$r/.github/workflows/ci.yml");
ck('php floor: CI tests on the floor, so a newer-only feature fails the build', str_contains($ci, "php-version: '8.1'"));
