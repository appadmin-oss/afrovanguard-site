<?php
/**
 * lib/quiet.php — no technical text ever reaches a visitor.
 *
 * Loaded first by lib/security.php and lib/bootstrap.php, so every page and API passes
 * through it. On the web it:
 *  - turns PHP's on-page error display off (the host's setting may have it on);
 *  - catches an uncaught exception or a fatal error and answers with the site's own
 *    branded page (500.html, or 503.html below the PHP floor), or a plain JSON error to
 *    an API call;
 *  - sends the real reason to the server's error log, never to the page.
 *
 * Written so that it parses on old PHP too (no str_contains, match or arrow functions):
 * it is the piece that has to run when the host's PHP is too old for the rest.
 * The command line (tests, tools, cron) keeps PHP's normal error output.
 * See ADR 0067.
 */

if (!defined('AV_QUIET')) {
    define('AV_QUIET', 1);
    if (!defined('AV_ROOT')) define('AV_ROOT', dirname(__DIR__));

    /** True for an API call: it is answered in JSON, not with a page. */
    function av_quiet_wants_json()
    {
        $accept = isset($_SERVER['HTTP_ACCEPT']) ? (string) $_SERVER['HTTP_ACCEPT'] : '';
        $script = isset($_SERVER['SCRIPT_NAME']) ? (string) $_SERVER['SCRIPT_NAME'] : '';
        return strpos($accept, 'json') !== false || strpos($script, 'api') !== false
            || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] !== '');
    }

    /** Throw away whatever was half-written and answer with the branded page. */
    function av_quiet_answer($code)
    {
        if (PHP_SAPI === 'cli') return;
        while (ob_get_level() > 0) @ob_end_clean();
        if (headers_sent()) return; // the page had started: nothing more is shown, and display is off
        http_response_code($code);
        header('Cache-Control: no-store');
        if ($code === 503) header('Retry-After: 600');
        if (av_quiet_wants_json()) {
            header('Content-Type: application/json; charset=utf-8');
            echo $code === 503
                ? '{"ok":false,"error":"The site is being updated. Please try again in a few minutes."}'
                : '{"ok":false,"error":"Something went wrong on our side. Please try again in a moment."}';
            return;
        }
        $page = AV_ROOT . '/' . ($code === 503 ? '503' : '500') . '.html';
        header('Content-Type: text/html; charset=utf-8');
        if (is_file($page)) readfile($page);
        else echo $code === 503 ? 'We will be back shortly.' : 'Something went wrong. Please try again in a moment.';
    }

    if (PHP_SAPI !== 'cli') {
        @ini_set('display_errors', '0');
        @ini_set('display_startup_errors', '0');
        @ini_set('html_errors', '0');
        @ini_set('log_errors', '1');

        set_exception_handler(function ($e) {
            error_log('[afrovanguard] uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
            av_quiet_answer(500);
        });
        register_shutdown_function(function () {
            $err = error_get_last();
            if ($err && in_array($err['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR), true)) {
                av_quiet_answer(500);
            }
        });
    }

    /* The PHP floor (composer.json pins the libraries to 8.1). Below it, the branded 503. */
    if (PHP_VERSION_ID < 80100) {
        error_log('[afrovanguard] PHP ' . PHP_VERSION . ' is below the 8.1 this site needs: set the host to PHP 8.2 or newer.');
        av_quiet_answer(503);
        exit(1);
    }
}
