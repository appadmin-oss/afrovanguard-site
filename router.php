<?php
/**
 * router.php — local development router for PHP's built-in server.
 * Emulates the production .htaccess rewrite for pretty Diary URLs.
 *
 *   php -S 127.0.0.1:8000 router.php
 *
 * Not used in production (Apache + .htaccess handles routing there).
 */
declare(strict_types=1);

$uri  = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/';
$path = __DIR__ . $uri;

// Never serve the data directory — production's .htaccess refuses ^db/ (and
// db/private writes its own deny), but this router served any file it found,
// so the private store (receipts, donor and contact records) was readable here.
if (preg_match('~^/db(/|$)~i', $uri)) { http_response_code(403); echo 'Forbidden'; return true; }
// Mirror the root .htaccess's dotfile rule (.env beside index.php, .htaccess,
// .git …) except .well-known, and its refusal of the settings file and template.
if (preg_match('~(^|/)\.(?!well-known/|\.|/|$)~', $uri)
    || preg_match('~^/config(\.example)?(\.[a-z0-9]+)*\.php$|^/config(\.example)?\.php\.~i', $uri)) {
    http_response_code(403); echo 'Forbidden'; return true;
}
// Mirror the root .htaccess: command-line tools, the test suite, vendor code and
// the STS form backups are never web endpoints. Without this the dev server ran
// scripts/seed-mentor-200.php and tests/run.php for anybody who asked.
if (preg_match('~^/(tools|scripts|bin|tests|deploy|docs|vendor|partials|lib)(/|$)~i', $uri)
    || preg_match('~^/projects/sts/ceo/api/data(/|$)~i', $uri)) { http_response_code(403); echo 'Forbidden'; return true; }

// verify.afrovanguard.org.ng (mirrors .htaccess, ADR 0038): assets as files, every other path a code to check.
if (preg_match('~^verify\.~i', (string) ($_SERVER['HTTP_HOST'] ?? '')) && !preg_match('~^/(assets/|favicon\.ico$|robots\.txt$)~', $uri)) {
    if (preg_match('~^/([^/]*)$~', $uri, $vm) && $vm[1] !== '' && $vm[1] !== 'verify') $_GET['code'] = rawurldecode($vm[1]);
    require __DIR__ . '/verify/index.php'; return true;
}

// Published PDFs. `php -S` answers every request with the whole file — no
// Range, no ETag, no caching — so a viewer's byte-range fetch of page 1 would
// download everything. In production Apache serves these static files itself
// (.htaccess, "PDFs"); here DocStream does the same job, and /doc/<name>.pdf
// is the named route doc.php answers in both.
if (preg_match('~^/doc/([a-z0-9-]+)\.pdf$~', $uri, $m)) { $_GET['name'] = $m[1]; require __DIR__ . '/doc.php'; return true; }
if (str_ends_with(strtolower($uri), '.pdf')) {
    require_once __DIR__ . '/lib/DocStream.php';
    $docKey = DocStream::keyForPath($uri);
    if ($docKey !== null) DocStream::send($docKey);
}

// Audio (the anthem recording). Without Range a browser cannot seek in it, so
// pressing a line of the anthem would restart the song. Apache does this itself.
if (preg_match('~^/assets/audio/[a-z0-9-]+\.(mp3|m4a|ogg)$~', $uri, $m) && is_file(__DIR__ . $uri)) {
    $f = __DIR__ . $uri; $size = (int) filesize($f); $a = 0; $z = $size - 1;
    header('Content-Type: ' . ['mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'ogg' => 'audio/ogg'][$m[1]]);
    header('Accept-Ranges: bytes');
    if (preg_match('/^bytes=(\d*)-(\d*)$/', (string) ($_SERVER['HTTP_RANGE'] ?? ''), $r) && ($r[1] !== '' || $r[2] !== '')) {
        if ($r[1] === '') { $a = max(0, $size - (int) $r[2]); } else { $a = (int) $r[1]; if ($r[2] !== '') $z = min($z, (int) $r[2]); }
        if ($a > $z) { http_response_code(416); header("Content-Range: bytes */$size"); return true; }
        http_response_code(206); header("Content-Range: bytes $a-$z/$size");
    }
    header('Content-Length: ' . ($z - $a + 1));
    $h = fopen($f, 'rb'); fseek($h, $a); echo fread($h, $z - $a + 1); fclose($h);
    return true;
}

// Serve existing static files (css, js, images, .html) directly.
// /llms.txt for AI assistants (mirrors .htaccess).
if ($uri === '/llms.txt') { require __DIR__ . '/llms.php'; return true; }

// LCASP 2027 is at /projects/sts/lcasp/; the short /lcasp and the old LCASP
// 2026 address forward there (mirrors .htaccess). Before the real-file branch below.
if (preg_match('~^/lcasp/?$|^/projects/sts/lcasp\.html$~', $uri)) { header('Location: /projects/sts/lcasp/', true, 301); return true; }

// Meeting diaries from Claude (ADR 0024): OAuth discovery, the API and the MCP connector (mirrors .htaccess).
if (preg_match('~^/\.well-known/oauth-(authorization-server|protected-resource)(/.*)?$~', $uri, $m)) { $_GET['kind'] = $m[1] === 'authorization-server' ? 'as' : 'resource'; require __DIR__ . '/oauth/metadata.php'; return true; }
if (preg_match('~^/api/(diaries|attendance|members)/?$~', $uri, $m)) { $_GET['route'] = $m[1]; require __DIR__ . '/integrations/meetings.php'; return true; }
if (preg_match('~^/mcp/?$~', $uri)) { require __DIR__ . '/mcp.php'; return true; }

if ($uri !== '/' && is_file($path)) { return false; }

// Serve real directories that ship their own index.php (e.g. /academy/studio/)
// before the generic pretty-route patterns below can swallow them. Apache does
// this via DirectoryIndex in production; emulate it for the dev server.
if ($uri !== '/' && is_dir($path) && is_file(rtrim($path, '/') . '/index.php')) {
    require rtrim($path, '/') . '/index.php';
    return true;
}

// Africa GATES moved to its own site. Before the static-file branch above?
// No — that branch already ran, and projects/africa-gates/ now holds only a
// redirect of its own, so both paths agree. This catches the deeper URLs.
if (preg_match('~^/projects/africa-gates/?(.*)$~', $uri, $m)) {
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    header('Location: https://afg.afrovanguard.org.ng/' . $m[1] . ($qs ? '?' . $qs : ''), true, 301);
    return true;
}

// /project/… (singular) and the expressions' long names go to their real pages (mirrors .htaccess and 404.html).
if (($to = av_project_alias($uri)) !== null) {
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    header('Location: ' . $to . ($qs ? '?' . $qs : ''), true, 301);
    return true;
}

// Street-To-Stardom's own site: the old copy's paths go there (mirrors .htaccess).
if (preg_match('~^/projects/sts/((?:about|team|impact|units|programs|get-involved|blog|contact|ceo)(?:/.*)?)$~', $uri, $m)) {
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    header('Location: https://sts.afrovanguard.org.ng/' . $m[1] . ($qs ? '?' . $qs : ''), true, 301);
    return true;
}

// The CACENTRE door: /cacentre and /cacentre/<path on the far side>.
// A member's pass for the CACENTRE gate.
if (preg_match('~^/gate-pass/?$~', $uri)) { require __DIR__ . '/gate-pass.php'; return true; }
// A shared quote of the week: /quote/week-N (quote.php).
if (preg_match('~^/quote/week-([0-9]{1,2})/?$~', $uri, $m)) { $_GET['week'] = $m[1]; require __DIR__ . '/quote.php'; return true; }
// The appeals feed Home reads (.htaccess: give/feed.json → give/feed.php?format=json).
if ($uri === '/give/feed.json') { $_GET['format'] = 'json'; chdir(__DIR__ . '/give'); require __DIR__ . '/give/feed.php'; return true; }
if ($uri === '/give/feed.xml')  { $_GET['format'] = 'rss'; chdir(__DIR__ . '/give'); require __DIR__ . '/give/feed.php'; return true; }
// A member card's QR: /q/AVQR-… — the holder's page (q.php).
if (preg_match('~^/q/(AVQR-[A-Za-z0-9]+)/?$~i', $uri, $m)) { $_GET['c'] = $m[1]; require __DIR__ . '/q.php'; return true; }
if (preg_match('~^/cacentre/?$~', $uri)) { require __DIR__ . '/cacentre.php'; return true; }
if (preg_match('~^/cacentre/(.+)$~', $uri, $m)) {
    $_GET['p'] = $m[1];
    require __DIR__ . '/cacentre.php';
    return true;
}

// Custom-owned /blog/* → /diary/* (301)
if (preg_match('~^/blog/?(.*)$~', $uri, $m)) {
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    header('Location: /diary/' . $m[1] . ($qs ? '?' . $qs : ''), true, 301);
    return true;
}

// Diary SEO endpoints
if ($uri === '/diary/sitemap.xml') { require __DIR__ . '/diary/sitemap.php'; return true; }
if ($uri === '/diary/feed.xml')    { require __DIR__ . '/diary/feed.php'; return true; }
if (preg_match('~^/diary/og/([a-z0-9-]+)\.png$~', $uri, $m)) { $_GET['slug'] = $m[1]; require __DIR__ . '/diary/og.php'; return true; }

// Diary pretty routes
if (preg_match('~^/diary/?$~', $uri)) { require __DIR__ . '/diary/index.php'; return true; }
if (preg_match('~^/diary/me/?$~', $uri)) { require __DIR__ . '/diary/me.php'; return true; }
if (preg_match('~^/diary/series/([a-z0-9-]+)/?$~', $uri, $m)) { $_GET['slug'] = $m[1]; require __DIR__ . '/diary/series.php'; return true; }
// Reference-code URLs (AVD-2608-0003) — matched before the slug rule, which is
// lowercase-only. Mirrors the same rule in .htaccess.
if (preg_match('~^/diary/([A-Za-z]{3}-[0-9]{4}-[0-9]{4,})/?$~', $uri, $m)) {
    $_GET['code'] = $m[1];
    require __DIR__ . '/diary/article.php';
    return true;
}
if (preg_match('~^/diary/([a-z0-9-]+)/?$~', $uri, $m)) {
    $_GET['slug'] = $m[1];
    require __DIR__ . '/diary/article.php';
    return true;
}

if ($uri === '/events/calendar.ics') { require __DIR__ . '/events/ics.php'; return true; }
if (preg_match('~^/events/([a-z0-9-]+)/?$~', $uri, $m)) { $_GET['slug'] = $m[1]; require __DIR__ . '/events/view.php'; return true; }
if (preg_match('~^/ethos/?$~', $uri)) { require __DIR__ . '/ethos/index.php'; return true; }
if (preg_match('~^/anthem/?$~', $uri)) { require __DIR__ . '/anthem/index.php'; return true; }
if (preg_match('~^/philosophy/?$~', $uri)) { require __DIR__ . '/philosophy/index.php'; return true; }
if (preg_match('~^/constitution/?$~', $uri)) { require __DIR__ . '/constitution/index.php'; return true; }
if (preg_match('~^/constitution/download/?$~', $uri)) { require __DIR__ . '/constitution/download.php'; return true; }

// Standalone sign-in page (a real /login/ folder in prod; routed here for dev).
if (preg_match('~^/login/?$~', $uri)) { require __DIR__ . '/login/index.php'; return true; }

// Google sign-in endpoints (real /auth/ folder in prod; routed here for dev).
if (preg_match('~^/auth/google/(start|callback|connect|disconnect)/?$~', $uri, $m)) { $_GET['action'] = $m[1]; require __DIR__ . '/auth/google.php'; return true; }

// Google real-time push receiver (Calendar/Drive watch channels).
if (preg_match('~^/webhooks/google/?$~', $uri)) { require __DIR__ . '/webhooks/google.php'; return true; }
if (preg_match('~^/webhooks/chat/?$~', $uri)) { require __DIR__ . '/webhooks/chat.php'; return true; }

// Member portal (real /portal/ folder in prod; routed here for dev).
if (preg_match('~^/portal/?$~', $uri)) { require __DIR__ . '/portal/index.php'; return true; }

// People directory + profiles (custom)
if (preg_match('~^/(team|our-team|our-people|leadership|staff)/?$~', $uri)) { header('Location: /people/', true, 301); return true; }
if ($uri === '/indexnow.txt') { require __DIR__ . '/indexnow.php'; return true; }
if (preg_match('~^/people/?$~', $uri)) { require __DIR__ . '/people/index.php'; return true; }
if (preg_match('~^/people/organogram/?$~', $uri)) { require __DIR__ . '/people/organogram/index.php'; return true; }
if (preg_match('~^/people/organogram/download/?$~', $uri)) { require __DIR__ . '/people/organogram/download.php'; return true; }
if (preg_match('~^/gallery/([ap][0-9]+)(?:-[^/]*)?/?$~', $uri, $mm)) { $_GET['k'] = $mm[1]; require __DIR__ . '/gallery/album.php'; return true; }
// An impact report's year: /reports/impact/YYYY/ (ADR 0081).
if (preg_match('~^/reports/impact/([0-9]{4})/?$~', $uri, $mm)) { $_GET['year'] = $mm[1]; require __DIR__ . '/reports/impact/index.php'; return true; }
if (preg_match('~^/projects/record/([0-9]+)(?:-[^/]*)?/?$~', $uri, $mm)) { $_GET['id'] = $mm[1]; require __DIR__ . '/projects/record.php'; return true; }
if (preg_match('~^/people/([0-9]+)(?:-[^/]*)?/impact/?$~', $uri, $mm)) { $_GET['id'] = $mm[1]; require __DIR__ . '/people/impact.php'; return true; }
if (preg_match('~^/people/([0-9]+)(?:-[^/]*)?/?$~', $uri, $m)) { $_GET['id'] = $m[1]; require __DIR__ . '/people/index.php'; return true; }

// Academy pretty routes
if ($uri === '/academy/pay' || $uri === '/academy/pay.php') { require __DIR__ . '/academy/pay.php'; return true; }
if ($uri === '/academy/sitemap.xml') { require __DIR__ . '/academy/sitemap.php'; return true; }
if ($uri === '/academy/dns/og.png') { require __DIR__ . '/academy/dns/og.php'; return true; }
if ($uri === '/academy/dns/summit.ics') { require __DIR__ . '/academy/dns/summit.ics.php'; return true; }
if (preg_match('~^/academy/og/([a-z0-9-]+)\.png$~', $uri, $m)) { $_GET['slug'] = $m[1]; require __DIR__ . '/academy/og.php'; return true; }
if (preg_match('~^/academy/?$~', $uri)) { require __DIR__ . '/academy/index.php'; return true; }
if (preg_match('~^/academy/my/?$~', $uri)) { require __DIR__ . '/academy/my.php'; return true; }
if (preg_match('~^/academy/programmes/?$~', $uri)) { require __DIR__ . '/academy/programme.php'; return true; }
if (preg_match('~^/academy/programmes/([a-z0-9-]+)/?$~', $uri, $m)) { $_GET['slug'] = $m[1]; require __DIR__ . '/academy/programme.php'; return true; }
if (preg_match('~^/academy/programmes/([a-z0-9-]+)/certificate/?$~', $uri, $m)) { $_GET['slug'] = $m[1]; $_GET['cert'] = '1'; require __DIR__ . '/academy/programme.php'; return true; }
if (preg_match('~^/academy/teach/grading/?$~', $uri)) { require __DIR__ . '/academy/grading.php'; return true; }
if (preg_match('~^/academy/([a-z0-9-]+)/grades/?$~', $uri, $m)) { $_GET['course'] = $m[1]; require __DIR__ . '/academy/grades.php'; return true; }
if (preg_match('~^/academy/([a-z0-9-]+)/discussions/?$~', $uri, $m)) { $_GET['course'] = $m[1]; require __DIR__ . '/academy/forum.php'; return true; }
if (preg_match('~^/academy/([a-z0-9-]+)/discussions/([0-9]+)/?$~', $uri, $m)) { $_GET['course'] = $m[1]; $_GET['thread'] = $m[2]; require __DIR__ . '/academy/forum.php'; return true; }
if (preg_match('~^/academy/teach/?$~', $uri)) { require __DIR__ . '/academy/teach.php'; return true; }
if (preg_match('~^/academy/teach/([a-z0-9-]+)/?$~', $uri, $m)) { $_GET['course'] = $m[1]; require __DIR__ . '/academy/teach.php'; return true; }
if (preg_match('~^/academy/([a-z0-9-]+)/grades/?$~', $uri, $m)) { $_GET['course'] = $m[1]; require __DIR__ . '/academy/grades.php'; return true; }
if (preg_match('~^/academy/([a-z0-9-]+)/certificate/?$~', $uri, $m)) { $_GET['course'] = $m[1]; require __DIR__ . '/academy/certificate.php'; return true; }
if (preg_match('~^/academy/([a-z0-9-]+)/learn/?$~', $uri, $m)) { $_GET['course'] = $m[1]; require __DIR__ . '/academy/learn.php'; return true; }
if (preg_match('~^/academy/([a-z0-9-]+)/learn/([a-z0-9-]+)/?$~', $uri, $m)) { $_GET['course'] = $m[1]; $_GET['lesson'] = $m[2]; require __DIR__ . '/academy/learn.php'; return true; }
if (preg_match('~^/academy/([a-z0-9-]+)/?$~', $uri, $m)) {
    $_GET['slug'] = $m[1];
    require __DIR__ . '/academy/course.php';
    return true;
}

// Extension-less root pages: /about → about.html, /donate → donate.html, …
// then /name → name.php. Mirrors the production .htaccess so dev matches prod.
if (preg_match('~^/([a-z0-9_-]+)/?$~', $uri, $m)) {
    if (is_file(__DIR__ . '/' . $m[1] . '.html')) { header('Content-Type: text/html; charset=UTF-8'); readfile(__DIR__ . '/' . $m[1] . '.html'); return true; }
    if (is_file(__DIR__ . '/' . $m[1] . '.php'))  { require __DIR__ . '/' . $m[1] . '.php'; return true; }
}

/* Fallback. The built-in server's own 404 is a bare "Not Found" in Times New
   Roman, which is not what a visitor to the live site sees — Apache serves
   404.html via ErrorDocument. Serving the same file here, with the same
   status, means a broken link looks the same in development as in production
   and nobody has to discover the difference on the live site. */
/* A directory that has an index — including the site root, which never
   reaches the is_file() check at the top because $uri is exactly '/'. Apache
   answers these from DirectoryIndex; the built-in server does too, so hand
   them back to it rather than calling them missing. */
$dir = rtrim(__DIR__ . $uri, '/');
if (is_dir($dir)) {
    foreach (['index.html', 'index.php'] as $idx) {
        if (is_file($dir . '/' . $idx)) return false;
    }
}

http_response_code(404);
$page = __DIR__ . '/404.html';
if (is_file($page)) { readfile($page); return true; }
return false;

/** Where a mistyped expression address belongs, or null. /project/sts → /projects/sts/,
    /projects/street-to-stardom → /projects/sts/. Kept in step with the script in 404.html. */
function av_project_alias(string $uri): ?string
{
    if (!preg_match('~^/(projects?)(?:/([^/]*))?(/.*)?$~i', $uri, $m)) return null;
    $alias = ['street-to-stardom' => 'sts', 'streettostardom' => 'sts', 'techome' => 'techhome', 'tech-home' => 'techhome',
              'kingdom-advancement-project' => 'kap', 'business-executive-club' => 'bec', 'careerhub' => 'career-hub', 'media-pro' => 'mediapro'];
    $slug = strtolower($m[2] ?? ''); $rest = $m[3] ?? '';
    /* The record directory and the org-wide page (ADR 0078): the bare record folder and the old names. */
    if (strtolower($m[1]) === 'projects' && ($rest === '' || $rest === '/')) {
        if ($slug === '') return '/expressions/';            // the hub moved (ADR 0079)
        if ($slug === 'record') return '/projects/records/';
        if ($slug === 'org' || $slug === 'across-afrovanguard') return '/projects/across/';
    }
    $known = isset($alias[$slug]);
    if (strtolower($m[1]) === 'projects' && !$known) return null;
    $slug = $alias[$slug] ?? $slug;
    return $slug === '' ? '/expressions/' : '/projects/' . rawurlencode($slug) . ($rest !== '' ? $rest : '/');
}

