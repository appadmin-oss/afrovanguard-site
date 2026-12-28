<?php
/**
 * audio.php — the site's recordings (assets/audio/*.mp3|m4a|ogg) and song videos (assets/video/*.mp4,
 * ADR 0148), by byte range and never compressed.
 *
 * A browser seeks in a song, and an iPhone plays one at all, only when the server answers
 * Range requests with 206. A compressed response cannot be range-addressed, and the live
 * host compresses everything (Cloudflare brotli, found 2026-12-28). So .htaccess sends
 * /assets/audio/<name>.<ext> here, and this answers it plain: Accept-Ranges, 206 for a
 * range, and Cache-Control no-transform, which tells Cloudflare and the host to leave the
 * bytes alone. The page links each file with ?v=<content hash> (lib/Anthem.php), so a
 * stamped request is cached for a year. router.php serves the dev server the same way.
 */
declare(strict_types=1);

$uri = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
if (!preg_match('~^/assets/(audio|video)/([a-z0-9-]+)\.(mp3|m4a|ogg|mp4)$~', $uri, $m)) { http_response_code(404); exit; }
$m = [$m[0], $m[2], $m[3], $m[1]];
$f = __DIR__ . '/assets/' . $m[3] . '/' . $m[1] . '.' . $m[2];
if (!is_file($f)) { http_response_code(404); exit; }

$size = (int) filesize($f); $a = 0; $z = $size - 1;
$etag = '"' . substr(md5($m[1] . $size . filemtime($f)), 0, 16) . '"';
header('Content-Type: ' . ['mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'ogg' => 'audio/ogg', 'mp4' => 'video/mp4'][$m[2]]);
header('Accept-Ranges: bytes');
header('ETag: ' . $etag);
header('Cache-Control: ' . (isset($_GET['v']) ? 'public, max-age=31536000, immutable' : 'public, max-age=3600') . ', no-transform');
header('X-Content-Type-Options: nosniff');
if (function_exists('apache_setenv')) { @apache_setenv('no-gzip', '1'); }
@ini_set('zlib.output_compression', '0');
while (ob_get_level() > 0) ob_end_clean();

if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag && empty($_SERVER['HTTP_RANGE'])) { http_response_code(304); exit; }
if (preg_match('/^bytes=(\d*)-(\d*)$/', (string) ($_SERVER['HTTP_RANGE'] ?? ''), $r) && ($r[1] !== '' || $r[2] !== '')) {
    if ($r[1] === '') { $a = max(0, $size - (int) $r[2]); } else { $a = (int) $r[1]; if ($r[2] !== '') $z = min($z, (int) $r[2]); }
    if ($a > $z || $a >= $size) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
    http_response_code(206); header("Content-Range: bytes $a-$z/$size");
}
header('Content-Length: ' . ($z - $a + 1));
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') exit;
$h = fopen($f, 'rb'); fseek($h, $a); $left = $z - $a + 1;
while ($left > 0 && !feof($h)) { $chunk = (string) fread($h, min(262144, $left)); echo $chunk; $left -= strlen($chunk); flush(); }
fclose($h);
