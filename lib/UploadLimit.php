<?php
/**
 * lib/UploadLimit.php — the most this host takes in one request, said before
 * and after the upload (ADR 0120).
 *
 * PHP drops the whole body of a form post that is over post_max_size: the
 * endpoint then sees an empty form and answered with whatever an empty form
 * means to it ("Choose a photo", "Bad token."), after the person had waited
 * for every byte to go up. guard() answers such a request at once, in plain
 * words, with 413. maxBytes() goes on every page (render_head's
 * <meta name="av-upload-max">) so assets/site/busy.js can say so before
 * anything is sent.
 */
declare(strict_types=1);

final class UploadLimit
{
    /** A php.ini size ("8M", "2G", "512K", "0") in bytes; unlimited is PHP_INT_MAX. */
    public static function iniBytes(string $v): int
    {
        $v = trim($v);
        if ($v === '' || $v === '0' || $v === '-1') return PHP_INT_MAX;
        $n = (int) $v;
        switch (strtolower(substr($v, -1))) {
            case 'g': $n *= 1024;   // fall through
            case 'm': $n *= 1024;   // fall through
            case 'k': $n *= 1024;
        }
        return $n > 0 ? $n : PHP_INT_MAX;
    }

    /** The largest file one request can carry on this host: the smaller of the two limits. */
    public static function maxBytes(?string $uploadMax = null, ?string $postMax = null): int
    {
        return min(self::iniBytes($uploadMax ?? (string) ini_get('upload_max_filesize')),
                   self::iniBytes($postMax ?? (string) ini_get('post_max_size')));
    }

    /** "8 MB", "1.5 MB", "600 KB". */
    public static function label(int $bytes): string
    {
        if ($bytes >= 1048576) { $m = $bytes / 1048576; return ($m >= 10 || floor($m) == $m ? (string) (int) round($m) : number_format($m, 1)) . ' MB'; }
        return max(1, (int) round($bytes / 1024)) . ' KB';
    }

    /**
     * Was this request a form post PHP threw away for its size, or that carries a
     * file PHP kept out for its size? Only form bodies: a raw body (JSON, a
     * recording's bytes) is still readable.
     */
    public static function tooBig(array $server, array $post, array $files, ?string $postMax = null): bool
    {
        if (strtoupper((string) ($server['REQUEST_METHOD'] ?? '')) !== 'POST') return false;
        $type = strtolower((string) ($server['CONTENT_TYPE'] ?? ''));
        if (!str_starts_with($type, 'multipart/form-data') && !str_starts_with($type, 'application/x-www-form-urlencoded')) return false;
        $len = (int) ($server['CONTENT_LENGTH'] ?? 0);
        if ($len > self::iniBytes($postMax ?? (string) ini_get('post_max_size')) && $post === [] && $files === []) return true;
        return self::fileOverLimit($files);
    }

    /** A file PHP kept out for being over upload_max_filesize (or the form's MAX_FILE_SIZE). */
    public static function fileOverLimit(array $files): bool
    {
        $hit = false;
        array_walk_recursive($files, static function ($v, $k) use (&$hit) {
            if ($k === 'error' && in_array((int) $v, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) $hit = true;
        });
        if ($hit) return true;
        foreach ($files as $f) {                       /* several files under one name: error is a list */
            if (is_array($f) && isset($f['error']) && is_array($f['error'])) {
                foreach ($f['error'] as $e) if (in_array((int) $e, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) return true;
            }
        }
        return false;
    }

    public static function message(?int $max = null): string
    {
        return 'That file is too big to upload. The most you can send at once is ' . self::label($max ?? self::maxBytes()) . '.';
    }

    /** Wants JSON: a page script's request (fetch with a token, or asking for JSON). */
    public static function wantsJson(array $server): bool
    {
        return !empty($server['HTTP_X_CSRF_TOKEN']) || !empty($server['HTTP_X_REQUESTED_WITH'])
            || str_contains(strtolower((string) ($server['HTTP_ACCEPT'] ?? '')), 'json');
    }

    /** Called by lib/bootstrap.php on every request. */
    public static function guard(): void
    {
        if (PHP_SAPI === 'cli' || !self::tooBig($_SERVER, $_POST, $_FILES)) return;
        $msg = self::message();
        error_log('[upload] refused: ' . (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) . ' bytes to ' . (string) ($_SERVER['REQUEST_URI'] ?? ''));
        http_response_code(413);
        header('Cache-Control: no-store');
        if (self::wantsJson($_SERVER)) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => $msg]);
            exit;
        }
        header('Content-Type: text/html; charset=utf-8');
        $back = (string) ($_SERVER['HTTP_REFERER'] ?? '/');
        if (!preg_match('#^/|^https?://' . preg_quote((string) ($_SERVER['HTTP_HOST'] ?? ''), '#') . '/#', $back)) $back = '/';
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>File too big</title>'
           . '<style>body{font-family:"Source Sans 3",system-ui,sans-serif;background:#FAF9F6;color:#111827;display:grid;place-items:center;min-height:100vh;margin:0;padding:16px}main{max-width:440px}a{color:#8A6406;font-weight:600}</style></head>'
           . '<body><main><h1 style="font-size:22px">File too big</h1><p>' . htmlspecialchars($msg, ENT_QUOTES) . ' Choose a smaller file and try again.</p>'
           . '<p><a href="' . htmlspecialchars($back, ENT_QUOTES) . '">Go back</a></p></main></body></html>';
        exit;
    }
}
